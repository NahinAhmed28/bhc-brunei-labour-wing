<?php

namespace App\Console\Commands;

use App\Models\Worker;
use App\Services\ApplicantTokenResolver;
use App\Services\BhcReferenceService;
use App\Services\WorkerHistoryService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-off cleanup of workers' BHC numbers (Applicant Entry value, source_bhc_no):
 * - removes the date appended after ";", ":" or a line break ("071/26;03/02/2026" -> "071/26");
 * - links workers without a token to the token their BHC No. now matches, when exactly one does
 *   (same rules as the Applicant Entry sync).
 * Every change goes to the worker's edit history and the audit trail. Without --apply nothing is written.
 * Output shows counts and IDs only, never personal data.
 */
class CleanWorkerBhcNumbersCommand extends Command
{
    protected $signature = 'workers:clean-bhc-numbers {--apply : Write the changes (default: dry run)}';

    protected $description = 'Remove dates after BHC numbers on workers and link the workers that then match one token';

    public function handle(ApplicantTokenResolver $resolver): int
    {
        $apply = (bool) $this->option('apply');
        $totals = ['checked' => 0, 'bhc_cleaned' => 0, 'token_linked' => 0, 'still_unlinked_no_token' => 0, 'still_unlinked_ambiguous' => 0, 'still_unlinked_unreadable' => 0];
        $examples = [];

        Worker::query()->whereNotNull('source_bhc_no')->orderBy('id')->chunkById(200, function ($workers) use ($resolver, $apply, &$totals, &$examples) {
            foreach ($workers as $worker) {
                $totals['checked']++;
                $cleaned = BhcReferenceService::withoutDate($worker->source_bhc_no);
                $tokenId = $worker->token_id === null ? $resolver->resolve($cleaned, $worker->source_company_name) : null;
                $changesBhc = $cleaned !== $worker->source_bhc_no;

                if ($worker->token_id === null && $tokenId === null) {
                    $reference = ApplicantTokenResolver::canonicalReference($cleaned);
                    $totals[$reference === null ? 'still_unlinked_unreadable' : ($resolver->hasTokens($reference) ? 'still_unlinked_ambiguous' : 'still_unlinked_no_token')]++;
                }
                if (! $changesBhc && $tokenId === null) {
                    continue;
                }

                $totals['bhc_cleaned'] += $changesBhc ? 1 : 0;
                $totals['token_linked'] += $tokenId !== null ? 1 : 0;
                if (count($examples) < 10) {
                    $examples[] = [$worker->id, $changesBhc ? 'yes' : '', $tokenId ?? ''];
                }
                if (! $apply) {
                    continue;
                }

                DB::transaction(function () use ($worker, $cleaned, $changesBhc, $tokenId) {
                    $before = WorkerHistoryService::snapshot($worker);
                    $worker->source_bhc_no = $cleaned;
                    if ($tokenId !== null) {
                        $worker->token_id = $tokenId;
                    }
                    $worker->timestamps = false; // a data correction, not an edit of the worker
                    $worker->saveQuietly();
                    $worker->timestamps = true;
                    WorkerHistoryService::record('bhc-cleanup', $worker, $before, null, implode('; ', array_filter([
                        $changesBhc ? 'BHC No. cleanup: date removed' : null,
                        $tokenId !== null ? 'token linked by BHC No.' : null,
                    ])));
                });
            }
        });

        $this->table(['Result', 'Workers'], collect($totals)->map(fn ($count, $label) => [str_replace('_', ' ', $label), $count])->values()->all());
        if ($examples !== []) {
            $this->line('First changes (worker ID / date removed / token ID linked):');
            $this->table(['Worker', 'Date removed', 'Token linked'], $examples);
        }
        $this->info($apply ? 'Changes written.' : 'Dry run: nothing was written. Run again with --apply to write these changes.');

        return self::SUCCESS;
    }
}
