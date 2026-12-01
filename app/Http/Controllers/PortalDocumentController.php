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

        return Storage::disk('local')->download($document->path, $document->original_name);
    }

    public function preview(Token $token, Document $document): StreamedResponse
    {
        $this->authorizeDocument($token, $document);
        abort_unless(in_array($document->mime_type, ['application/pdf', 'image/jpeg', 'image/png'], true), 404);

        return Storage::disk('local')->response($document->path, $document->original_name, [
            'Content-Type' => $document->mime_type,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function authorizeDocument(Token $token, Document $document): void
    {
        Gate::authorize('view', $token);
        abort_unless($document->token_id === $token->id && $document->worker_id === null
            && in_array($document->type, ['demand-letter', 'confirmation-letter', Document::CHECKLIST_TYPE], true), 404);
        abort_unless(Storage::disk('local')->exists($document->path), 404);
    }
}
