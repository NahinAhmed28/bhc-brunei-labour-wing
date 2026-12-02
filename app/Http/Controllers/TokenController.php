<?php

namespace App\Http\Controllers;

use App\Http\Requests\TokenRequest;
use App\Models\Agency;
use App\Models\Company;
use App\Models\Token;
use App\Models\TokenCategory;
use App\Models\TokenTransferHistory;
use App\Models\User;
use App\Services\AuditService;
use App\Services\TokenChecklistService;
use App\Services\TokenJourneyService;
use App\Services\TokenTimelineService;
use App\TokenActivityEvent;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TokenController extends Controller
{
    public function index(Request $r): View|JsonResponse
    {
        $r->validate([
            'created_by' => 'nullable|integer|exists:users,id',
            'holder_id' => 'nullable|integer|exists:users,id',
            'bhc_number' => 'nullable|string|max:100',
            'from_date' => 'nullable|date_format:Y-m-d',
            'to_date' => 'nullable|date_format:Y-m-d'.($r->filled('from_date') ? '|after_or_equal:from_date' : ''),
        ]);

        $tokens = Token::with(['company', 'agency', 'category', 'currentHolder.role', 'creator.role'])->withExists(['activities as has_portal_resubmission' => fn (Builder $activities): Builder => $activities->where('event', TokenActivityEvent::Resubmitted)])->withCount('workers')->when($r->q, function ($q, $v) {
            $q->where(function ($s) use ($v) {
                $s->where('token_number', 'like', "%$v%")->orWhere('bhc_number', 'like', "%$v%")->orWhereHas('company', fn ($x) => $x->where('name', 'like', "%$v%"))->orWhereHas('agency', fn ($x) => $x->where('name', 'like', "%$v%"));
            });
        })->when($r->company_id, fn ($q, $v) => $q->where('company_id', $v))->when($r->agency_id, fn ($q, $v) => $q->where('agency_id', $v))->when($r->company_name, fn ($q, $v) => $q->whereHas('company', fn ($companyQuery) => $companyQuery->where('name', 'like', "%$v%")))->when($r->agency_name, fn ($q, $v) => $q->whereHas('agency', fn ($agencyQuery) => $agencyQuery->where('name', 'like', "%$v%")))->when($r->category_id, fn ($q, $v) => $q->where('token_category_id', $v))->when($r->filled('holder_id'), fn ($q) => $q->onDeskOf($r->integer('holder_id')))->when($r->boesl_status, fn ($q, $v) => $q->where('boesl_status', $v))->when($r->bhc_status === 'pending', fn ($q) => $q->whereNull('bhc_number'))->when($r->bhc_status === 'assigned', fn ($q) => $q->whereNotNull('bhc_number'))->when($r->created === 'today', fn ($q) => $q->whereDate('created_at', today()))->when($r->boolean('to_receive'), fn ($q) => $q->waitingForReceipt())->when($r->pre_selected !== null && $r->pre_selected !== '', fn ($q) => $q->where('pre_selected', $r->boolean('pre_selected')))
            ->when($r->filled('created_by'), fn (Builder $query): Builder => $query->where('created_by', $r->integer('created_by')))
            ->when($r->filled('bhc_number'), fn (Builder $query): Builder => $query->where('bhc_number', 'like', '%'.$r->input('bhc_number').'%'))
            ->when($r->filled('from_date'), fn (Builder $query): Builder => $query->whereDate('received_on', '>=', $r->input('from_date')))
            ->when($r->filled('to_date'), fn (Builder $query): Builder => $query->whereDate('received_on', '<=', $r->input('to_date')))
            ->latest('received_on')->paginate(15)->withQueryString();

        if ($r->expectsJson()) {
            return response()->json([
                'html' => view('tokens.results', ['tokens' => $tokens])->render(),
                'matching_count' => number_format($tokens->total()),
            ]);
        }

        return view('tokens.index', ['tokens' => $tokens, 'toReceiveCount' => Token::waitingForReceipt()->count(), 'preSelectedCount' => Token::where('pre_selected', true)->count(), 'companies' => Company::orderBy('name')->get(), 'agencies' => Agency::orderBy('name')->get(), 'categories' => TokenCategory::orderBy('name')->get(), 'users' => User::orderBy('name')->get(['id', 'name'])]);
    }

    public function create(Request $request)
    {
        return view('tokens.form', $this->formData(new Token([
            'received_on' => today(),
            'received_by' => $request->user()->name,
            'current_holder_id' => $request->user()->id,
            'boesl_status' => 'pending',
            'visa_status' => 'pending',
            'file_status' => 'pending',
        ])));
    }

    public function store(TokenRequest $r)
    {
        // status_note is not a tokens column; it is saved on the status history row.
        $data = $r->safe()->except(['change_reason', 'status_note']);
        $statusNote = trim((string) $r->validated('status_note')) ?: null;
        $requestedTokenNumber = trim((string) ($data['token_number'] ?? ''));
        unset($data['token_number']);
        $data['site_visit_required'] = $r->boolean('site_visit_required');
        $category = TokenCategory::findOrFail($data['token_category_id']);
        $isVA = $category->isVisaAttestation();
        $isChangePreWorker = $category->isChangePreWorker();
        $data['pre_selected'] = $category->isDemandLetterSubmission() && $r->boolean('pre_selected');
        $data['demanded_workers'] = $category->isDemandLetterSubmission() ? $data['demanded_workers'] : null;
        $data['required_visa_attestation'] = $isVA ? $data['required_visa_attestation'] : null;
        $data['required_worker_changes'] = $isChangePreWorker ? $data['required_worker_changes'] : null;

        $token = DB::transaction(function () use ($r, $data, $category, $requestedTokenNumber, $statusNote) {
            $data['token_number'] = $requestedTokenNumber !== ''
                ? $requestedTokenNumber
                : $this->randomNumber($category);
            $data['created_by'] = $r->user()->id;
            $data['updated_by'] = $r->user()->id;
            $data['received_by'] = $r->user()->name;
            $data['current_holder_id'] = $r->user()->id;
            $t = Token::create($data);
            if ($t->current_holder_id) {
                TokenTransferHistory::create(['token_id' => $t->id, 'new_holder_id' => $t->current_holder_id, 'transferred_by' => $r->user()->id, 'transferred_at' => now(), 'remarks' => 'Initial file assignment']);
            }
            // A token created with a status other than pending gets a history row (with its note).
            $this->recordStatusChanges($t, ['boesl_status' => 'pending', 'file_status' => 'pending'], $r->user()->id, $statusNote);
            AuditService::record('create', 'tokens', $t, [], $t->toArray());

            return $t;
        });

        return redirect()->to($token->staffUrl($r->user()))->with('success', 'Token created. Printable PDF is ready.');
    }

    public function show(Token $token)
    {
        $token->load(['company', 'agency', 'category', 'currentHolder.role', 'creator.role', 'workers', 'transferHistories.previousHolder', 'transferHistories.newHolder', 'transferHistories.transferredBy', 'statusHistories.changedBy', 'documents']);

        $timeline = TokenTimelineService::forToken($token);
        if (auth()->user()->isAdmin()) {
            $token->load('feedback.creator', 'feedback.resolver', 'paymentVerifier');
        }
        $checklistRows = TokenChecklistService::rows($token);

        return view('tokens.show', compact('token', 'timeline', 'checklistRows'));
    }

    public function modal(Token $token)
    {
        $token->load([
            'company',
            'agency',
            'category',
            'currentHolder.role',
            'creator.role',
            'updater',
            'workers',
            'transferHistories.previousHolder',
            'transferHistories.newHolder',
            'transferHistories.transferredBy',
            'statusHistories.changedBy',
            'documents' => fn ($query) => $query
                ->whereNull('worker_id')
                ->whereIn('type', ['confirmation-letter', 'demand-letter'])
                ->orderByDesc('version')
                ->orderByDesc('id'),
        ]);

        $tokenDocuments = $this->latestTokenDocumentCollections($token->documents);

        $timeline = TokenTimelineService::forToken($token);
        $checklistRows = TokenChecklistService::rows($token);

        return view('tokens.modal', compact('token', 'tokenDocuments', 'timeline', 'checklistRows'));
    }

    public function workersModal(Token $token): View
    {
        $token->load([
            'company',
            'agency',
            'workers' => fn ($query) => $query->orderBy('full_name'),
        ]);

        return view('tokens.workers-modal', compact('token'));
    }

    public function edit(Token $token)
    {
        $token->load(['creator.role', 'transferHistories.previousHolder', 'transferHistories.newHolder', 'transferHistories.transferredBy', 'statusHistories.changedBy', 'workers']);
        $tokenDocuments = $this->latestTokenDocumentCollections($token->documents()
            ->whereNull('worker_id')
            ->whereIn('type', ['confirmation-letter', 'demand-letter'])
            ->orderByDesc('version')
            ->orderByDesc('id')
            ->get());

        $timeline = TokenTimelineService::forToken($token);
        $token->load('feedback.creator', 'feedback.resolver');
        $checklistRows = TokenChecklistService::rows($token);

        return view('tokens.form', $this->formData($token) + compact('tokenDocuments', 'timeline', 'checklistRows'));
    }

    public function update(TokenRequest $r, Token $token)
    {
        if ($r->filled('current_holder_id') && User::find($r->integer('current_holder_id'))?->isPortalUser()) {
            return back()->withErrors(['current_holder_id' => 'Choose an active staff member as the file holder.'])->withInput();
        }
        $data = $r->safe()->except(['change_reason', 'status_note']);
        $statusNote = trim((string) $r->validated('status_note')) ?: null;
        // A cancelled token keeps its status; it is changed only by the Cancel action.
        if ($token->file_status === 'cancelled') {
            unset($data['file_status']);
        }
        if (trim((string) ($data['token_number'] ?? '')) === '') {
            unset($data['token_number']);
        }
        $changeReason = $r->validated('change_reason');
        $protected = ['token_number', 'company_id', 'agency_id', 'demanded_workers', 'required_visa_attestation', 'required_worker_changes'];
        if (! $r->user()->isSuperAdmin()) {
            $data = Arr::except($data, $protected);
        } else {
            foreach ($protected as $field) {
                if (array_key_exists($field, $data) && (string) $token->$field !== (string) $data[$field] && ! $r->filled('change_reason')) {
                    return back()->withErrors(['change_reason' => 'A reason is required when protected token fields change.'])->withInput();
                }
            }
        }

        $data['site_visit_required'] = $r->boolean('site_visit_required');

        $categoryId = $data['token_category_id'] ?? $token->token_category_id;
        $category = TokenCategory::findOrFail($categoryId);
        $isVA = $category->isVisaAttestation();
        $isChangePreWorker = $category->isChangePreWorker();

        if ($r->user()->isSuperAdmin()) {
            $data['demanded_workers'] = $category->isDemandLetterSubmission() ? $data['demanded_workers'] : null;
            $data['required_visa_attestation'] = $isVA ? $data['required_visa_attestation'] : null;
            $data['required_worker_changes'] = $isChangePreWorker ? $data['required_worker_changes'] : null;
        }

        $data['pre_selected'] = $category->isDemandLetterSubmission() && $r->boolean('pre_selected');

        DB::transaction(function () use ($r, $token, $data, $changeReason, $statusNote, $protected) {
            $token = Token::query()->lockForUpdate()->findOrFail($token->id);
            if ($token->isAwaitingReceipt()) {
                throw ValidationException::withMessages(['token' => 'Receive this token before editing it.']);
            }
            $old = $token->toArray();
            if ($token->file_status === 'cancelled' || $token->cancelled_at !== null) {
                unset($data['file_status']);
            }
            if ($r->user()->isSuperAdmin() && ! $r->filled('change_reason')) {
                foreach ($protected as $field) {
                    if (array_key_exists($field, $data) && (string) $token->$field !== (string) $data[$field]) {
                        throw ValidationException::withMessages(['change_reason' => 'A reason is required when protected token fields change.']);
                    }
                }
            }
            $previousHolder = $token->current_holder_id;
            $token->update($data + ['updated_by' => $r->user()->id]);
            TokenJourneyService::recordFieldChanges($token, $old, $r->user(), $changeReason);
            $this->recordStatusChanges($token, $old, $r->user()->id, $statusNote);
            if ((string) $previousHolder !== (string) $token->current_holder_id) {
                TokenTransferHistory::create(['token_id' => $token->id, 'previous_holder_id' => $previousHolder, 'new_holder_id' => $token->current_holder_id, 'transferred_by' => $r->user()->id, 'transferred_at' => now(), 'remarks' => $changeReason]);
            }
            AuditService::record('update', 'tokens', $token, $old, $token->fresh()->toArray(), $changeReason);
        });

        return redirect()->route('tokens.edit', $token)->with('success', 'Token updated and transfer history recorded.');
    }

    public function pdf(Request $request, Token $token)
    {
        $token->load(['company', 'agency', 'category', 'creator.role']);
        $shouldDownload = $request->boolean('download');
        AuditService::record($shouldDownload ? 'download-pdf' : 'view-pdf', 'tokens', $token);
        $safeTokenNumber = (string) Str::of($token->token_number)
            ->replaceMatches('/[^A-Za-z0-9._-]+/', '-')
            ->trim('-');
        $filename = ($safeTokenNumber !== '' ? $safeTokenNumber : 'token-'.$token->id).'.pdf';
        $pdf = Pdf::loadView('pdf.token', compact('token'))->setPaper('a4');

        return $shouldDownload ? $pdf->download($filename) : $pdf->stream($filename);
    }

    public function cancel(Request $r, Token $token)
    {
        abort_unless($r->user()->isSuperAdmin(), 403);
        $data = $r->validate(['reason' => 'required|max:1000']);
        $old = $token->toArray();
        DB::transaction(function () use ($r, $token, $old, $data) {
            $token->update(['file_status' => 'cancelled', 'cancelled_at' => now(), 'updated_by' => $r->user()->id]);
            $this->recordStatusChanges($token, $old, $r->user()->id, $data['reason']);
            AuditService::record('cancel', 'tokens', $token, $old, $token->fresh()->toArray(), $data['reason']);
        });

        return back()->with('success', 'Token cancelled and retained for audit.');
    }

    /** A row in the token's status history for each status (Send to BOESL, token status) that changed. */
    private function recordStatusChanges(Token $token, array $old, int $userId, ?string $note): void
    {
        TokenJourneyService::recordStatusChanges($token, $old, $userId, $note);
    }

    private function formData(Token $token): array
    {
        $categories = TokenCategory::query()
            ->where(fn ($query) => $query->where('is_active', true)->when(
                $token->token_category_id,
                fn ($categoryQuery, $categoryId) => $categoryQuery->orWhereKey($categoryId),
            ))
            ->orderBy('display_order')
            ->get();

        return ['token' => $token, 'companies' => Company::where('is_active', true)->orderBy('name')->get(), 'agencies' => Agency::where('is_active', true)->orderBy('name')->get(), 'categories' => $categories, 'users' => User::staff()->with('role')->where('is_active', true)->orderBy('name')->get()];
    }

    private function randomNumber(TokenCategory $category): string
    {
        return Token::randomNumber($category);
    }

    private function latestTokenDocumentCollections(Collection $documents): Collection
    {
        return $documents
            ->groupBy('type')
            ->map(fn (Collection $typeDocuments) => $typeDocuments
                ->unique('collection_key')
                ->values());
    }
}
