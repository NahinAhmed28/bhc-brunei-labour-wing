<?php

namespace App\Http\Controllers;

use App\Http\Requests\DocumentRequirementRequest;
use App\Models\DocumentCheckpoint;
use App\Models\DocumentRequirement;
use App\Models\TokenCategory;
use App\Models\TokenChecklistItem;
use App\Services\AuditService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The required-document checklist of a token category, managed from the category's edit page. */
class DocumentRequirementController extends Controller
{
    public function create(TokenCategory $tokenCategory): View
    {
        return view('token-categories.requirements.form', [
            'tokenCategory' => $tokenCategory,
            'requirement' => new DocumentRequirement([
                'is_required' => true,
                'max_file_size_mb' => 10,
                'is_active' => true,
                'display_order' => (int) $tokenCategory->documentRequirements()->max('display_order') + 1,
            ]),
            'checkpointText' => '',
        ]);
    }

    public function store(DocumentRequirementRequest $request, TokenCategory $tokenCategory): RedirectResponse
    {
        DB::transaction(function () use ($request, $tokenCategory): void {
            $requirement = $tokenCategory->documentRequirements()->create($request->requirementData());
            $this->syncCheckpoints($requirement, $request->checkpointLines());
            AuditService::record('create', 'document-requirements', $requirement, [], $this->auditValues($requirement));
        });

        return redirect()->to(route('token-categories.edit', $tokenCategory).'#required-documents')->with('success', 'Required document added.');
    }

    public function edit(TokenCategory $tokenCategory, DocumentRequirement $documentRequirement): View
    {
        return view('token-categories.requirements.form', [
            'tokenCategory' => $tokenCategory,
            'requirement' => $documentRequirement,
            'checkpointText' => $this->checkpointText($documentRequirement),
        ]);
    }

    public function update(DocumentRequirementRequest $request, TokenCategory $tokenCategory, DocumentRequirement $documentRequirement): RedirectResponse
    {
        DB::transaction(function () use ($request, $documentRequirement): void {
            $old = $this->auditValues($documentRequirement);
            $documentRequirement->update($request->requirementData());
            $this->syncCheckpoints($documentRequirement, $request->checkpointLines());
            AuditService::record('update', 'document-requirements', $documentRequirement, $old, $this->auditValues($documentRequirement->fresh()));
        });

        return redirect()->to(route('token-categories.edit', $tokenCategory).'#required-documents')->with('success', 'Required document updated.');
    }

    /** A document already used by a token is deactivated so its uploads and reviews keep their label. */
    public function destroy(Request $request, TokenCategory $tokenCategory, DocumentRequirement $documentRequirement): RedirectResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);

        $old = $this->auditValues($documentRequirement);
        if ($documentRequirement->checklistItems()->exists()) {
            $documentRequirement->update(['is_active' => false]);
            AuditService::record('deactivate', 'document-requirements', $documentRequirement, $old, $this->auditValues($documentRequirement->fresh()));
            $message = 'Required document deactivated. Tokens that already use it keep their files.';
        } else {
            $documentRequirement->delete();
            AuditService::record('delete', 'document-requirements', $documentRequirement, $old);
            $message = 'Required document removed.';
        }

        return redirect()->to(route('token-categories.edit', $tokenCategory).'#required-documents')->with('success', $message);
    }

    /**
     * Makes the section's checkpoints match the typed lines: a line whose label is already a checkpoint
     * keeps it (and its checks on applications), taking the line's reference and position; other lines
     * become new checkpoints, and checkpoints no longer listed are deleted with their checks. When the
     * set changes, sections of undecided applications take the status of their checkpoints again.
     *
     * @param  list<array{checklist_reference: ?string, label: string}>  $lines
     */
    private function syncCheckpoints(DocumentRequirement $requirement, array $lines): void
    {
        $remaining = $requirement->checkpoints()->get()->keyBy(fn (DocumentCheckpoint $checkpoint): string => mb_strtolower($checkpoint->label));
        $setChanged = false;

        foreach ($lines as $index => $line) {
            $values = $line + ['display_order' => $index + 1];
            $checkpoint = $remaining->pull(mb_strtolower($line['label']));
            if ($checkpoint === null) {
                $requirement->checkpoints()->create($values);
                $setChanged = true;
            } else {
                $checkpoint->update($values);
            }
        }

        foreach ($remaining as $checkpoint) {
            $checkpoint->delete();
            $setChanged = true;
        }

        if ($setChanged) {
            $this->resyncUndecidedSections($requirement);
        }
    }

    private function resyncUndecidedSections(DocumentRequirement $requirement): void
    {
        $requirement->load('checkpoints');

        TokenChecklistItem::query()
            ->where('document_requirement_id', $requirement->id)
            ->whereHas('token', fn (Builder $tokens): Builder => $tokens->whereNull('accepted_at')->whereNull('cancelled_at')
                ->where(fn (Builder $status): Builder => $status->whereNull('file_status')->orWhereNotIn('file_status', ['approved', 'rejected', 'cancelled'])))
            ->with('checkpointReviews')
            ->each(fn (TokenChecklistItem $item): mixed => $item->setRelation('requirement', $requirement)->syncStatusFromCheckpoints());
    }

    /** The checkpoints as the form's textarea shows them: one per line, "REF | label" when there is a reference. */
    private function checkpointText(DocumentRequirement $requirement): string
    {
        return $requirement->checkpoints()->get()
            ->map(fn (DocumentCheckpoint $checkpoint): string => $checkpoint->checklist_reference === null ? $checkpoint->label : $checkpoint->checklist_reference.' | '.$checkpoint->label)
            ->implode("\n");
    }

    /** @return array<string, mixed> The requirement's columns and its checkpoint lines, for the audit trail. */
    private function auditValues(DocumentRequirement $requirement): array
    {
        $checkpointText = $this->checkpointText($requirement);

        return $requirement->withoutRelations()->toArray() + ['checkpoints' => $checkpointText === '' ? [] : explode("\n", $checkpointText)];
    }
}
