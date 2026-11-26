<?php

namespace App\Http\Controllers;

use App\Http\Requests\WorkerRequest;
use App\Models\Token;
use App\Models\Worker;
use App\Models\WorkerStatusHistory;
use App\Services\ApplicantEntryPushService;
use App\Services\AuditService;
use App\Services\BhcReferenceService;
use App\Services\WorkerHistoryService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class WorkerController extends Controller
{
    /** Yes / pending filter values for IC, insurance and registration. */
    public const YES_PENDING = ['yes', 'pending'];

    public function index(Request $r)
    {
        $filters = $r->validate([
            'q' => 'nullable|string|max:255',
            'bhc_no' => 'nullable|string|max:100',
            'flight_from' => 'nullable|date_format:Y-m-d',
            'flight_to' => 'nullable|date_format:Y-m-d'.($r->filled('flight_from') ? '|after_or_equal:flight_from' : ''),
            'flight_on' => 'nullable|date_format:Y-m-d',
            'flight_status' => ['nullable', 'in:'.implode(',', Worker::STATUS_OPTIONS['flight_status'])],
            'insurance' => 'nullable|in:'.implode(',', self::YES_PENDING),
            'ic' => 'nullable|in:'.implode(',', self::YES_PENDING),
            'registered' => 'nullable|in:'.implode(',', self::YES_PENDING),
            'linked' => 'nullable|in:yes,no',
            'token' => 'nullable|integer|exists:tokens,id',
            'per_page' => 'nullable|integer|min:5|max:100',
        ], [
            'flight_to.after_or_equal' => 'Flight date "to" must be on or after "from".',
        ], [
            'flight_from' => 'flight date from',
            'flight_to' => 'flight date to',
            'flight_on' => 'flight date',
        ]);

        $search = trim((string) ($filters['q'] ?? ''));
        $bhcNo = trim((string) ($filters['bhc_no'] ?? ''));
        $compact = fn (string $value): string => preg_replace('/[^A-Za-z0-9]/', '', $value) ?? '';
        $compactColumn = fn (string $column): string => "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$column}, '-', ''), '/', ''), ' ', ''), '.', ''), '_', '')";
        $received = fn ($query, string $column, ?string $value) => match ($value) {
            'yes' => $query->where($column, 'received'),
            'pending' => $query->where($column, 'pending'),
            default => $query,
        };

        $workers = Worker::with('token.company', 'token.agency')
            ->when($search !== '', function ($query) use ($search, $compact, $compactColumn) {
                $normalizedReference = $compact($search);
                $query->where(function ($workerQuery) use ($normalizedReference, $search, $compactColumn) {
                    $workerQuery
                        ->where('full_name', 'like', "%{$search}%")
                        ->orWhere('passport_number', 'like', "%{$search}%")
                        ->orWhere('registration_number', 'like', "%{$search}%")
                        ->orWhere('demand_reference', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhere('source_bhc_no', 'like', "%{$search}%")
                        ->orWhereHas('token', function ($tokenQuery) use ($normalizedReference, $search, $compactColumn) {
                            $tokenQuery
                                ->where('token_number', 'like', "%{$search}%")
                                ->orWhere('bhc_number', 'like', "%{$search}%")
                                ->when($normalizedReference !== '', function ($referenceQuery) use ($normalizedReference, $compactColumn) {
                                    $referenceQuery
                                        ->orWhereRaw($compactColumn('token_number').' LIKE ?', ["%{$normalizedReference}%"])
                                        ->orWhereRaw($compactColumn('bhc_number').' LIKE ?', ["%{$normalizedReference}%"]);
                                });
                        });
                });
            })
            // BHC No.: the linked token's number, or the number Applicant Entry sent for an unlinked worker.
            ->when($bhcNo !== '', function ($query) use ($bhcNo, $compact, $compactColumn) {
                $patterns = self::bhcSearchPatterns($bhcNo, $compact);
                $matches = fn ($q, string $column) => $q->where(function ($inner) use ($column, $bhcNo, $patterns, $compactColumn) {
                    $inner->where($column, 'like', "%{$bhcNo}%");
                    foreach ($patterns as $pattern) {
                        $inner->orWhereRaw($compactColumn($column).' LIKE ?', ["%{$pattern}%"]);
                    }
                });
                $query->where(fn ($bhcQuery) => $bhcQuery
                    ->whereHas('token', fn ($tokenQuery) => $matches($tokenQuery, 'bhc_number'))
                    ->orWhere(fn ($sourceQuery) => $matches($sourceQuery->whereNull('token_id'), 'source_bhc_no')));
            })
            ->when($filters['flight_on'] ?? null, fn ($q, $v) => $q->whereDate('flight_date', $v))
            ->when($filters['flight_from'] ?? null, fn ($q, $v) => $q->whereDate('flight_date', '>=', $v))
            ->when($filters['flight_to'] ?? null, fn ($q, $v) => $q->whereDate('flight_date', '<=', $v))
            ->when($filters['flight_status'] ?? null, fn ($q, $v) => $q->where('flight_status', $v))
            ->when($filters['insurance'] ?? null, fn ($q, $v) => $received($q, 'insurance_status', $v))
            ->when($filters['ic'] ?? null, fn ($q, $v) => $received($q, 'ic_status', $v))
            ->when(($filters['registered'] ?? null) === 'yes', fn ($q) => $q->whereNotNull('registration_date'))
            ->when(($filters['registered'] ?? null) === 'pending', fn ($q) => $q->whereNull('registration_date'))
            // Opened from a token's pop-up: only the workers linked to that token.
            ->when($filters['token'] ?? null, fn ($q, $v) => $q->where('token_id', $v))
            ->when(($filters['linked'] ?? null) === 'yes', fn ($q) => $q->whereNotNull('token_id'))
            ->when(($filters['linked'] ?? null) === 'no', fn ($q) => $q->whereNull('token_id'))
            ->latest()
            ->paginate((int) ($filters['per_page'] ?? 15))
            ->withQueryString();

        $bhcTokens = BhcReferenceService::tokensByReference($workers->getCollection()->map(fn (Worker $worker) => $worker->token?->bhc_number)->filter());

        if ($r->expectsJson()) {
            return response()->json([
                'html' => view('workers.results', compact('workers', 'bhcTokens'))->render(),
                'matching_count' => number_format($workers->total()),
            ]);
        }

        $tokenFilter = isset($filters['token']) ? Token::with('company')->withCount('workers')->find($filters['token']) : null;

        return view('workers.index', compact('workers', 'bhcTokens', 'tokenFilter'));
    }

    /**
     * Compacted forms to match a typed BHC number against stored ones: "610/25", "BHC-610/2025" and
     * "bhc 610/25" all find BHC-610/2025 and BHC-610/25.
     *
     * @return list<string>
     */
    private static function bhcSearchPatterns(string $typed, callable $compact): array
    {
        $patterns = [$compact($typed)];
        if (preg_match('/^(?:BHC[-\s]*)?(\d+)\/(\d{2}|\d{4})$/i', trim($typed), $parts) === 1) {
            $year = strlen($parts[2]) === 2 ? '20'.$parts[2] : $parts[2];
            $patterns[] = 'BHC'.((int) $parts[1]).$year;
            $patterns[] = 'BHC'.((int) $parts[1]).substr($year, 2);
        }

        return array_values(array_unique(array_filter($patterns, fn (string $pattern): bool => $pattern !== '')));
    }

    public function create(Request $r)
    {
        $worker = new Worker(['token_id' => $r->token_id, 'nationality' => 'Bangladeshi', 'tracking_status' => 'pending', 'visa_status' => 'pending', 'flight_status' => 'pending', 'insurance_status' => 'pending', 'ic_status' => 'pending', 'medical_status' => 'pending', 'boesl_status' => 'pending']);

        return view('workers.form', ['worker' => $worker, 'tokens' => Token::with(['company', 'agency'])->withCount('workers')->where('file_status', '!=', 'cancelled')->latest()->get()]);
    }

    public function store(WorkerRequest $r)
    {
        $token = Token::findOrFail($r->token_id);
        $limit = $token->approved_workers ?: ($token->demanded_workers ?? $token->required_visa_attestation ?? $token->required_worker_changes);
        if ($limit !== null && $token->workers()->count() >= $limit && ! ($r->user()->isSuperAdmin() && $r->boolean('override_limit'))) {
            return back()->withErrors(['token_id' => 'This token has reached its approved worker limit.'])->withInput();
        }

        $data = $r->validated();
        unset($data['override_limit'], $data['override_reason']);
        $data = self::fillReceivedDates($data);
        $worker = DB::transaction(function () use ($r, $data) {
            $worker = Worker::create($data + ['created_by' => $r->user()->id, 'updated_by' => $r->user()->id]);
            WorkerHistoryService::record('create', $worker, [], reason: $r->input('override_reason'));

            return $worker;
        });

        return redirect()->route('workers.show', $worker)->with('success', 'Worker linked to token.');
    }

    public function show(Worker $worker): View
    {
        $worker->load(['token.company', 'token.agency', 'documents.uploader', 'statusHistories.user', 'changeHistories.user']);
        $bhcTokens = BhcReferenceService::matchingTokens($worker->token?->bhc_number ?? $worker->source_bhc_no);

        return view('workers.show', compact('worker', 'bhcTokens'));
    }

    /** Worker details for the pop-up opened from a row of the worker list (same data as the view page). */
    public function modal(Worker $worker): View
    {
        $worker->load(['token.company', 'token.agency', 'documents', 'changeHistories' => fn ($query) => $query->with('user')->limit(30)]);
        $bhcTokens = BhcReferenceService::matchingTokens($worker->token?->bhc_number ?? $worker->source_bhc_no);

        return view('workers.modal', compact('worker', 'bhcTokens'));
    }

    public function edit(Worker $worker)
    {
        $bhcTokens = BhcReferenceService::matchingTokens($worker->token?->bhc_number ?? $worker->source_bhc_no);

        return view('workers.form', ['worker' => $worker, 'bhcTokens' => $bhcTokens, 'tokens' => Token::with(['company', 'agency'])->withCount('workers')->where('file_status', '!=', 'cancelled')->latest()->get()]);
    }

    public function update(WorkerRequest $r, Worker $worker)
    {
        $data = $r->validated();
        if (! $r->user()->isSuperAdmin()) {
            unset($data['token_id']);
        }

        unset($data['override_limit'], $data['override_reason']);
        $data = self::fillReceivedDates($data);
        $old = $worker->toArray();
        $before = WorkerHistoryService::snapshot($worker);
        $audit = DB::transaction(function () use ($r, $worker, $data, $old, $before) {
            $worker->fill($data);
            if (! $worker->isDirty()) {
                return null;
            }
            $worker->updated_by = $r->user()->id;
            $worker->save();
            $this->recordStatusChanges($worker, $old, $r->user()->id);
            $changed = array_keys($worker->getChanges());
            $audit = WorkerHistoryService::record('update', $worker, $before);
            ApplicantEntryPushService::queueChanges($worker, $changed);

            return $audit;
        });

        return redirect()->route('workers.show', $worker)->with('success', $audit === null ? 'No changes to save.' : 'Worker details updated.');
    }

    /**
     * One-click "Mark registered", like the Applicant Entry BHC page: stamps today's registration
     * date (when none is set) and moves tracking from pending to in-progress.
     */
    public function markRegistered(Request $r, Worker $worker)
    {
        // From the worker list, go back to the same list page (filters and page kept).
        $done = fn (string $message) => $r->input('return_to') === 'list'
            ? redirect()->to(url()->previous(route('workers.index')))->with('success', $message)
            : redirect()->route('workers.show', $worker)->with('success', $message);

        if ($worker->registration_date !== null) {
            return $done('Worker is already registered.');
        }

        $old = $worker->toArray();
        $before = WorkerHistoryService::snapshot($worker);
        DB::transaction(function () use ($r, $worker, $old, $before) {
            $worker->registration_date = now()->toDateString();
            if ($worker->tracking_status === 'pending' || $worker->tracking_status === null) {
                $worker->tracking_status = 'in-progress';
            }
            $worker->updated_by = $r->user()->id;
            $worker->save();
            $this->recordStatusChanges($worker, $old, $r->user()->id);
            $changed = array_keys($worker->getChanges());
            WorkerHistoryService::record('mark-registered', $worker, $before);
            ApplicantEntryPushService::queueChanges($worker, $changed);
        });

        return $done($r->input('return_to') === 'list' ? $worker->full_name.' marked as registered.' : 'Worker marked as registered.');
    }

    /** When a status is set to received without a date, use today (the Applicant Entry checkboxes do the same). */
    private static function fillReceivedDates(array $data): array
    {
        foreach (['ic_status' => 'ic_received_date', 'insurance_status' => 'insurance_date'] as $status => $date) {
            if (($data[$status] ?? null) === 'received' && array_key_exists($date, $data) && blank($data[$date])) {
                $data[$date] = now()->toDateString();
            }
        }

        return $data;
    }

    private function recordStatusChanges(Worker $worker, array $old, int $userId): void
    {
        foreach (array_keys(Worker::STATUS_OPTIONS) as $field) {
            if (($old[$field] ?? null) !== $worker->$field) {
                WorkerStatusHistory::create(['worker_id' => $worker->id, 'field' => $field, 'previous_value' => $old[$field] ?? null, 'new_value' => $worker->$field, 'changed_by' => $userId]);
            }
        }
    }

    public function letter(Worker $worker, string $type)
    {
        abort_unless(in_array($type, ['d1', 'confirmation']), 404);
        $worker->load('token.company', 'token.agency');
        AuditService::record('generate-letter', 'workers', $worker, [], ['type' => $type]);

        return Pdf::loadView('pdf.letter', compact('worker', 'type'))->setPaper('a4')->download(strtoupper($type).'-'.$worker->passport_number.'.pdf');
    }
}
