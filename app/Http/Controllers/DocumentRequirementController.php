<?php

namespace App\Http\Controllers;

use App\Http\Requests\DocumentRequirementRequest;
use App\Models\DocumentRequirement;
use App\Models\TokenCategory;
use App\Services\AuditService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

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
        ]);
    }

    public function store(DocumentRequirementRequest $request, TokenCategory $tokenCategory): RedirectResponse
    {
        $requirement = $tokenCategory->documentRequirements()->create($request->requirementData());
        AuditService::record('create', 'document-requirements', $requirement, [], $requirement->toArray());

        return redirect()->to(route('token-categories.edit', $tokenCategory).'#required-documents')->with('success', 'Required document added.');
    }

    public function edit(TokenCategory $tokenCategory, DocumentRequirement $documentRequirement): View
    {
        return view('token-categories.requirements.form', ['tokenCategory' => $tokenCategory, 'requirement' => $documentRequirement]);
    }

    public function update(DocumentRequirementRequest $request, TokenCategory $tokenCategory, DocumentRequirement $documentRequirement): RedirectResponse
    {
        $old = $documentRequirement->toArray();
        $documentRequirement->update($request->requirementData());
        AuditService::record('update', 'document-requirements', $documentRequirement, $old, $documentRequirement->fresh()->toArray());

        return redirect()->to(route('token-categories.edit', $tokenCategory).'#required-documents')->with('success', 'Required document updated.');
    }

    /** A document already used by a token is deactivated so its uploads and reviews keep their label. */
    public function destroy(Request $request, TokenCategory $tokenCategory, DocumentRequirement $documentRequirement): RedirectResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);

        $old = $documentRequirement->toArray();
        if ($documentRequirement->checklistItems()->exists()) {
            $documentRequirement->update(['is_active' => false]);
            AuditService::record('deactivate', 'document-requirements', $documentRequirement, $old, $documentRequirement->fresh()->toArray());
            $message = 'Required document deactivated. Tokens that already use it keep their files.';
        } else {
            $documentRequirement->delete();
            AuditService::record('delete', 'document-requirements', $documentRequirement, $old);
            $message = 'Required document removed.';
        }

        return redirect()->to(route('token-categories.edit', $tokenCategory).'#required-documents')->with('success', $message);
    }
}
