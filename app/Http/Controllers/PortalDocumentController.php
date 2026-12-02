<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\Token;
use App\Services\AuditService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PortalDocumentController extends Controller
{
    public function download(Token $token, Document $document): StreamedResponse
    {
        $this->authorizeDocument($token, $document);
        AuditService::record('download-document', 'documents', $document);

        return $document->fileResponse('attachment');
    }

    public function preview(Token $token, Document $document): StreamedResponse
    {
        $this->authorizeDocument($token, $document);
        abort_unless(in_array($document->mime_type, ['application/pdf', 'image/jpeg', 'image/png'], true), 404);
        AuditService::record('preview-document', 'documents', $document);

        return $document->fileResponse();
    }

    /**
     * A portal user opens the token's own files, and the documents its checklist links from another token
     * (an attested demand letter or a reused verified document), which the service only lets the agency
     * link from its own tokens.
     */
    private function authorizeDocument(Token $token, Document $document): void
    {
        Gate::authorize('view', $token);
        $belongsToToken = $document->token_id === $token->id
            || $token->checklistItems()->where('attested_document_id', $document->id)->exists();
        abort_unless($belongsToToken && $document->worker_id === null
            && in_array($document->type, ['demand-letter', 'confirmation-letter', Document::CHECKLIST_TYPE], true), 404);
        abort_unless(Storage::disk('local')->exists($document->path), 404);
    }
}
