<?php

namespace App\Http\Controllers;

use App\Http\Requests\PortalTokenRequest;
use App\Models\Agency;
use App\Models\Company;
use App\Models\Document;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\User;
use App\Services\AuditService;
use App\Services\TokenJourneyService;
use App\Services\TokenTimelineService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class PortalTokenController extends Controller
{
    public function dashboard(Request $request): View
    {
        $query = Token::query()->visibleToPortal($request->user());
        $counts = [
            'total' => (clone $query)->count(),
            'action_needed' => (clone $query)->whereHas('openFeedback', fn (Builder $feedback): Builder => $feedback->whereNull('resubmitted_at'))->count(),
            'accepted' => (clone $query)->where(fn (Builder $accepted): Builder => $accepted->whereNotNull('accepted_at')->orWhere('file_status', 'approved'))->count(),
        ];
        $tokens = $query->with(['company', 'agency', 'category'])
            ->withCount(['openFeedback', 'openFeedback as action_needed_count' => fn (Builder $feedback): Builder => $feedback->whereNull('resubmitted_at')])
            ->latest('id')->limit(8)->get();

        return view('portal.dashboard', compact('counts', 'tokens'));
    }

    public function index(Request $request): View
    {
        $data = $request->validate(['q' => 'nullable|string|max:255', 'action_needed' => 'nullable|boolean']);
        $tokens = Token::query()->visibleToPortal($request->user())
            ->with(['company', 'agency', 'category'])
            ->withCount(['openFeedback', 'openFeedback as action_needed_count' => fn (Builder $feedback): Builder => $feedback->whereNull('resubmitted_at')])
            ->when($data['q'] ?? null, function (Builder $query, string $search): void {
                $query->where(function (Builder $matches) use ($search): void {
                    $matches->where('token_number', 'like', '%'.$search.'%')
                        ->orWhereHas('company', fn (Builder $company): Builder => $company->where('name', 'like', '%'.$search.'%'))
                        ->orWhereHas('agency', fn (Builder $agency): Builder => $agency->where('name', 'like', '%'.$search.'%'));
                });
            })
            ->when($request->boolean('action_needed'), fn (Builder $query): Builder => $query->whereHas('openFeedback', fn (Builder $feedback): Builder => $feedback->whereNull('resubmitted_at')))
            ->latest('id')->paginate(15)->withQueryString();

        return view('portal.index', compact('tokens'));
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Token::class);

        return view('portal.form', $this->formData(new Token, $request->user()));
    }

    public function store(PortalTokenRequest $request): RedirectResponse
    {
        $data = $this->demandData($request);
        $storedPath = null;

        try {
            $token = DB::transaction(function () use ($request, $data, &$storedPath): Token {
                $category = TokenCategory::findOrFail($data['token_category_id']);
                $token = Token::create($data + [
                    'token_number' => Token::randomNumber($category),
                    'submitted_via' => 'portal',
                    'received_on' => today(),
                    'created_by' => $request->user()->id,
                    'updated_by' => $request->user()->id,
                    'boesl_status' => 'pending',
                    'file_status' => 'pending',
                    'visa_status' => 'pending',
                ]);
                TokenJourneyService::recordSubmitted($token, $request->user());
                AuditService::record('portal-submit', 'tokens', $token, [], $data);

                if ($request->hasFile('demand_letter')) {
                    $file = $request->file('demand_letter');
                    $path = $file->store('documents/tokens/'.$token->id, 'local');
                    if ($path === false) {
                        throw ValidationException::withMessages(['demand_letter' => 'The demand letter could not be stored. Try again.']);
                    }
                    $storedPath = $path;
                    $document = Document::create([
                        'token_id' => $token->id,
                        'type' => 'demand-letter',
                        'collection_key' => (string) Str::uuid(),
                        'version' => 1,
                        'original_name' => $file->getClientOriginalName(),
                        'path' => $path,
                        'mime_type' => $file->getMimeType(),
                        'size' => $file->getSize(),
                        'uploaded_by' => $request->user()->id,
                    ]);
                    TokenJourneyService::recordDocument($token, $document, $request->user());
                    AuditService::record('upload-document', 'documents', $document);
                }

                return $token;
            });
        } catch (Throwable $exception) {
            if ($storedPath !== null) {
                Storage::disk('local')->delete($storedPath);
            }

            throw $exception;
        }

        return redirect()->route('portal.tokens.show', $token)
            ->with('success', $storedPath === null ? 'Token submitted.' : 'Token and demand letter submitted.')
            ->with('portal_submission_created', $token->id);
    }

    public function show(Request $request, Token $token): View
    {
        Gate::authorize('view', $token);
        $token->load([
            'company', 'agency', 'category', 'creator', 'feedback.creator', 'feedback.resolver',
            'documents' => fn (HasMany $documents): HasMany => $documents->whereNull('worker_id')->whereIn('type', ['demand-letter', 'confirmation-letter'])->with('uploader')->orderByDesc('version')->orderByDesc('id'),
        ]);
        $tokenDocuments = $token->documents->groupBy('type')->map(fn (Collection $documents): Collection => $documents->unique('collection_key')->values());
        $timeline = TokenTimelineService::forToken($token, true);

        return view('portal.show', compact('token', 'tokenDocuments', 'timeline'));
    }

    public function edit(Request $request, Token $token): View
    {
        Gate::authorize('update', $token);

        return view('portal.form', $this->formData($token, $request->user()));
    }

    public function update(PortalTokenRequest $request, Token $token): RedirectResponse
    {
        DB::transaction(function () use ($request, $token): void {
            $token = Token::query()->lockForUpdate()->findOrFail($token->id);
            Gate::authorize('update', $token);
            $old = $token->toArray();
            $token->update($this->demandData($request, $token) + ['updated_by' => $request->user()->id]);
            TokenJourneyService::recordFieldChanges($token, $old, $request->user());
            AuditService::record('portal-update', 'tokens', $token, $old, $token->toArray());
        });

        return redirect()->route('portal.tokens.show', $token)->with('success', 'Demand information updated.');
    }

    public function resubmit(Request $request, Token $token): RedirectResponse
    {
        Gate::authorize('resubmit', $token);
        $data = $request->validate(['note' => 'nullable|string|max:2000']);
        TokenJourneyService::resubmit($token, $request->user(), $data['note'] ?? null);

        return redirect()->route('portal.tokens.show', $token)->with('success', 'Token resubmitted for review.');
    }

    /** @return array<string, mixed> */
    private function demandData(PortalTokenRequest $request, ?Token $token = null): array
    {
        $data = $request->safe()->except(['demand_letter']);
        $user = $request->user();
        $category = TokenCategory::findOrFail($data['token_category_id']);
        if ($token instanceof Token) {
            $data['agency_id'] = $token->agency_id;
            $data['company_id'] = $token->company_id;
        } else {
            $data[$user->isAgency() ? 'agency_id' : 'company_id'] = $user->isAgency() ? $user->agency_id : $user->company_id;
        }
        $data['demanded_workers'] = $category->isDemandLetterSubmission() ? $data['demanded_workers'] : null;
        $data['required_visa_attestation'] = $category->isVisaAttestation() ? $data['required_visa_attestation'] : null;
        $data['required_worker_changes'] = $category->isChangePreWorker() ? $data['required_worker_changes'] : null;
        $data['pre_selected'] = $category->isDemandLetterSubmission() && $request->boolean('pre_selected');

        return $data;
    }

    /** @return array<string, mixed> */
    private function formData(Token $token, User $user): array
    {
        $token->loadMissing(['company', 'agency']);

        return [
            'token' => $token,
            'companies' => Company::where('is_active', true)->when($user->isCompany(), fn (Builder $query): Builder => $query->whereKey($user->company_id))->orderBy('name')->get(['id', 'name']),
            'agencies' => Agency::where('is_active', true)->when($user->isAgency(), fn (Builder $query): Builder => $query->whereKey($user->agency_id))->orderBy('name')->get(['id', 'name']),
            'categories' => TokenCategory::where('is_active', true)->orderBy('display_order')->get(),
        ];
    }
}
