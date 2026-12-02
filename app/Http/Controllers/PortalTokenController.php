<?php

namespace App\Http\Controllers;

use App\Http\Requests\PortalTokenRequest;
use App\Models\Company;
use App\Models\Document;
use App\Models\DocumentRequirement;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\User;
use App\Services\AuditService;
use App\Services\TokenChecklistService;
use App\Services\TokenJourneyService;
use App\Services\TokenTimelineService;
use App\TokenActivityEvent;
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
            'drafts' => Token::query()->withDrafts()->visibleToPortal($request->user())->where('is_draft', true)->count(),
        ];
        $tokens = $this->listQuery($request->user())->latest('id')->limit(8)->get();

        return view('portal.dashboard', compact('counts', 'tokens'));
    }

    public function index(Request $request): View
    {
        $data = $request->validate(['q' => 'nullable|string|max:255', 'action_needed' => 'nullable|boolean', 'drafts' => 'nullable|boolean']);
        $tokens = $this->listQuery($request->user())
            ->when($data['q'] ?? null, function (Builder $query, string $search): void {
                $query->where(function (Builder $matches) use ($search): void {
                    $matches->where('token_number', 'like', '%'.$search.'%')
                        ->orWhereHas('company', fn (Builder $company): Builder => $company->where('name', 'like', '%'.$search.'%'))
                        ->orWhereHas('agency', fn (Builder $agency): Builder => $agency->where('name', 'like', '%'.$search.'%'));
                });
            })
            ->when($request->boolean('action_needed'), fn (Builder $query): Builder => $query->whereHas('openFeedback', fn (Builder $feedback): Builder => $feedback->whereNull('resubmitted_at')))
            ->when($request->boolean('drafts'), fn (Builder $query): Builder => $query->where('is_draft', true))
            ->latest('id')->paginate(15)->withQueryString();

        return view('portal.index', compact('tokens'));
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Token::class);

        return view('portal.form', $this->formData(new Token, $request->user()));
    }

    /**
     * Every new application is first saved as a draft with its files. "Submit" then sends it to the
     * High Commission, unless a required document is missing: the draft keeps the files already
     * uploaded and its form shows what is still needed.
     */
    public function store(PortalTokenRequest $request): RedirectResponse
    {
        $user = $request->user();
        $data = $this->demandData($request);
        $storedPaths = [];

        try {
            [$token, $missing, $demandLetter] = DB::transaction(function () use ($request, $user, $data, &$storedPaths): array {
                $category = TokenCategory::findOrFail($data['token_category_id']);
                $token = Token::create($data + [
                    'token_number' => Token::randomNumber($category),
                    'submitted_via' => 'portal',
                    'is_draft' => true,
                    'received_on' => today(),
                    'created_by' => $user->id,
                    'updated_by' => $user->id,
                    'boesl_status' => 'pending',
                    'file_status' => 'pending',
                    'visa_status' => 'pending',
                ]);
                $demandLetter = $this->storeDemandLetter($request, $token, $storedPaths);
                TokenChecklistService::saveDocuments($token, $request, $user, $storedPaths);

                return [$token, ...$this->submitOrKeepDraft($request, $token, $data, $demandLetter)];
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($storedPaths);

            throw $exception;
        }

        return $this->afterDraftSave($request, $token, $missing, $demandLetter);
    }

    public function show(Request $request, Token $token): View
    {
        Gate::authorize('view', $token);
        $token->load([
            'company', 'agency', 'category', 'creator', 'feedback.creator', 'feedback.resolver',
            'documents' => fn (HasMany $documents): HasMany => $documents->whereNull('worker_id')->whereIn('type', ['demand-letter', 'confirmation-letter'])->with('uploader')->orderByDesc('version')->orderByDesc('id'),
        ]);
        $tokenDocuments = $token->documents->groupBy('type')->map(fn (Collection $documents): Collection => $documents->unique('collection_key')->values());
        $checklistRows = TokenChecklistService::rows($token);
        $timeline = TokenTimelineService::forToken($token, true);
        $decisionNote = $token->file_status === 'rejected'
            ? $token->activities->where('event', TokenActivityEvent::Rejected)->sortByDesc('id')->first()?->note
            : null;

        return view('portal.show', compact('token', 'tokenDocuments', 'checklistRows', 'timeline', 'decisionNote'));
    }

    public function edit(Request $request, Token $token): View
    {
        Gate::authorize('update', $token);

        return view('portal.form', $this->formData($token, $request->user()));
    }

    /**
     * A draft is saved (and optionally submitted) like a new application. A returned token saves its
     * corrections, records them for the High Commission, and with "resubmit" is sent back for review.
     */
    public function update(PortalTokenRequest $request, Token $token): RedirectResponse
    {
        $user = $request->user();
        $storedPaths = [];

        try {
            [$token, $missing, $demandLetter] = DB::transaction(function () use ($request, $user, $token, &$storedPaths): array {
                $token = Token::query()->withDrafts()->lockForUpdate()->findOrFail($token->id);
                Gate::authorize('update', $token);
                $old = $token->toArray();
                $data = $this->demandData($request, $token);
                $token->update($data + ['updated_by' => $user->id]);

                if ($token->is_draft) {
                    $demandLetter = $this->storeDemandLetter($request, $token, $storedPaths);
                    TokenChecklistService::saveDocuments($token, $request, $user, $storedPaths);

                    return [$token, ...$this->submitOrKeepDraft($request, $token, $data, $demandLetter)];
                }

                TokenJourneyService::recordFieldChanges($token, $old, $user);
                AuditService::record('portal-update', 'tokens', $token, $old, $token->toArray());
                $changes = TokenChecklistService::saveDocuments($token, $request, $user, $storedPaths);
                TokenJourneyService::recordChecklistDocuments($token, $changes, $user, $token->portal_notes);

                return [$token, $request->wantsToSubmit() ? TokenChecklistService::missingForSubmission($token) : [], null];
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($storedPaths);

            throw $exception;
        }

        if ($token->is_draft || $request->portalAction() === 'submit') {
            return $this->afterDraftSave($request, $token, $missing, $demandLetter);
        }

        if (! $request->wantsToSubmit()) {
            return redirect()->route('portal.tokens.show', $token)->with('success', 'Demand information updated.');
        }

        if ($missing !== []) {
            return redirect()->route('portal.tokens.edit', $token)->withErrors($missing)
                ->with('warning', 'Your changes were saved, but the token cannot be resubmitted yet. Replace the documents listed below.');
        }

        TokenJourneyService::resubmit($token, $user);

        return redirect()->route('portal.tokens.show', $token)->with('success', 'Your changes were saved and the token was resubmitted for review.');
    }

    public function resubmit(Request $request, Token $token): RedirectResponse
    {
        Gate::authorize('resubmit', $token);
        $data = $request->validate(['note' => 'nullable|string|max:2000']);
        TokenJourneyService::resubmit($token, $request->user(), $data['note'] ?? null);

        return redirect()->route('portal.tokens.show', $token)->with('success', 'Token resubmitted for review.');
    }

    /**
     * Inside the save transaction: submits a complete draft when the user asked to, otherwise records the
     * draft save. Returns what is still missing and the demand letter uploaded with this request.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: array<string, string>, 1: ?Document}
     */
    private function submitOrKeepDraft(PortalTokenRequest $request, Token $token, array $data, ?Document $demandLetter): array
    {
        $user = $request->user();
        $missing = $request->wantsToSubmit() ? TokenChecklistService::missingForSubmission($token) : [];

        if ($request->wantsToSubmit() && $missing === []) {
            TokenJourneyService::submit($token, $user, $data);
            if ($demandLetter !== null) {
                TokenJourneyService::recordDocument($token, $demandLetter, $user);
            }
        } else {
            // Drafts stay private to the agency, so the staff-visible audit trail keeps no content.
            AuditService::record('save-draft', 'tokens', $token);
        }
        if ($demandLetter !== null) {
            AuditService::record('upload-document', 'documents', $demandLetter);
        }

        return [$missing, $demandLetter];
    }

    /** @param array<string, string> $missing */
    private function afterDraftSave(PortalTokenRequest $request, Token $token, array $missing, ?Document $demandLetter): RedirectResponse
    {
        if (! $token->is_draft) {
            return redirect()->route('portal.tokens.show', $token)
                ->with('success', $demandLetter === null ? 'Token submitted.' : 'Token and demand letter submitted.')
                ->with('portal_submission_created', $token->id);
        }

        if ($request->wantsToSubmit()) {
            return redirect()->route('portal.tokens.edit', $token)->withErrors($missing)
                ->with('warning', 'Your draft was saved with the files you uploaded, but it cannot be submitted yet. Add the documents listed below, then submit.');
        }

        return redirect()->route('portal.tokens.edit', $token)->with('success', 'Draft saved. You can finish and submit it later.');
    }

    /** @param list<string> $storedPaths */
    private function storeDemandLetter(PortalTokenRequest $request, Token $token, array &$storedPaths): ?Document
    {
        if (! $request->hasFile('demand_letter')) {
            return null;
        }

        $file = $request->file('demand_letter');
        $path = $file->store('documents/tokens/'.$token->id, 'local');
        if ($path === false) {
            throw ValidationException::withMessages(['demand_letter' => 'The demand letter could not be stored. Try again.']);
        }
        $storedPaths[] = $path;

        return Document::create([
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
    }

    /** @return Builder<Token> The user's tokens and drafts, with what the status column needs. */
    private function listQuery(User $user): Builder
    {
        return Token::query()->withDrafts()->visibleToPortal($user)
            ->with(['company', 'agency', 'category'])
            ->withCount(['openFeedback', 'openFeedback as action_needed_count' => fn (Builder $feedback): Builder => $feedback->whereNull('resubmitted_at')])
            ->withExists(['feedback as has_resubmission' => fn (Builder $feedback): Builder => $feedback->whereNotNull('resubmitted_at')]);
    }

    /** @return array<string, mixed> */
    private function demandData(PortalTokenRequest $request, ?Token $token = null): array
    {
        $data = $request->safe()->except(['demand_letter', 'action', ...PortalTokenRequest::CHECKLIST_INPUTS]);
        $user = $request->user();
        $category = TokenCategory::findOrFail($data['token_category_id'] ?? $token?->token_category_id);
        $data['token_category_id'] = $category->id;
        if ($token instanceof Token) {
            $data['agency_id'] = $token->agency_id;
            $data['company_id'] = $token->company_id;
        } else {
            $data['agency_id'] = $user->agency_id;
        }
        $data['demanded_workers'] = $category->isDemandLetterSubmission() ? ($data['demanded_workers'] ?? null) : null;
        $data['required_visa_attestation'] = $category->isVisaAttestation() ? ($data['required_visa_attestation'] ?? null) : null;
        $data['required_worker_changes'] = $category->isChangePreWorker() ? ($data['required_worker_changes'] ?? null) : null;
        // Recommended workers stay fixed after submission. Only DLS uses their count for pre-selected workers.
        if ($token === null || $token->is_draft) {
            $recommended = $category->supportsRecommendedWorkers() && isset($data['recommended_workers']) ? (int) $data['recommended_workers'] : null;
            $data['recommended_workers'] = $recommended;
            $data['pre_selected'] = $category->isDemandLetterSubmission() && $recommended > 0;
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function formData(Token $token, User $user): array
    {
        $token->loadMissing(['company', 'agency', 'category']);
        $isCorrection = $token->exists && ! $token->is_draft;
        $categories = $isCorrection
            ? TokenCategory::whereKey($token->token_category_id)->get()
            : TokenCategory::where('is_active', true)->orderBy('display_order')->get();
        $categories->load(['documentRequirements' => fn (HasMany $requirements): HasMany => $requirements->where('is_active', true), 'documentRequirements.checkpoints']);

        return [
            'token' => $token,
            'companies' => Company::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'categories' => $categories,
            'checklistRows' => $token->exists ? TokenChecklistService::rows($token)->keyBy('key') : collect(),
            'attestedLetters' => TokenChecklistService::attestedDemandLetters($user, $token->exists ? $token->company_id : null),
            'reusableDocuments' => $this->reusableDocuments($token, $user, $categories),
            'hasDemandLetter' => $token->exists && $token->documents()->whereNull('worker_id')->where('type', 'demand-letter')->exists(),
            'uploadLimits' => ['files' => (int) ini_get('max_file_uploads'), 'bytes' => $this->postMaxBytes()],
        ];
    }

    /**
     * Verified documents the agency may reuse, by requirement id, for each section that allows it. A new
     * application does not have its company yet, so it gets the choices for every company the agency has
     * tokens for, and the form shows only those of the chosen company.
     *
     * @param  Collection<int, TokenCategory>  $categories
     * @return Collection<int, Collection<int, Document>>
     */
    private function reusableDocuments(Token $token, User $user, Collection $categories): Collection
    {
        $companyIds = $token->exists
            ? array_filter([$token->company_id])
            : Token::query()->visibleToPortal($user)->whereNotNull('company_id')->distinct()->pluck('company_id')->all();

        return $categories->flatMap(fn (TokenCategory $category): Collection => $category->documentRequirements)
            ->where('reusable_for_company', true)
            ->mapWithKeys(fn (DocumentRequirement $requirement): array => [
                $requirement->id => TokenChecklistService::reusableDocuments($user, $requirement, $companyIds, $token),
            ]);
    }

    /** post_max_size in bytes (0 when unlimited), so the form can warn before the browser sends too much. */
    private function postMaxBytes(): int
    {
        $value = trim((string) ini_get('post_max_size'));
        $number = (int) $value;

        return match (strtoupper(substr($value, -1))) {
            'G' => $number * 1024 ** 3,
            'M' => $number * 1024 ** 2,
            'K' => $number * 1024,
            default => $number,
        };
    }
}
