<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreTokenDocumentRequest;
use App\Models\Document;
use App\Models\Token;
use App\Models\User;
use App\Models\Worker;
use App\Services\AuditService;
use App\Services\TokenJourneyService;
use App\Services\WorkerHistoryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class DocumentController extends Controller
{
    /** Upload a worker document. Uploading a type that already exists replaces it with a new version. */
    public function store(Request $r, Worker $worker)
    {
        $data = $r->validateWithBag('documentUpload', [
            'type' => ['required', Rule::in(array_keys(Worker::DOCUMENT_TYPES))],
            'file' => 'required|file|mimes:'.Worker::DOCUMENT_MIMES.'|max:'.Worker::DOCUMENT_MAX_KB,
        ], [
            'file.mimes' => 'The file must be a PDF, JPG or PNG.',
            'file.max' => 'The file may not be larger than '.(Worker::DOCUMENT_MAX_KB / 1024).' MB.',
            'file.uploaded' => 'The file could not be uploaded. It may be larger than '.(Worker::DOCUMENT_MAX_KB / 1024).' MB.',
        ]);
        $file = $r->file('file');
        // Count removed versions too, so a version number is never reused.
        $version = (Document::withTrashed()->where('worker_id', $worker->id)->where('type', $data['type'])->max('version') ?? 0) + 1;
        $path = $file->store('documents/'.$worker->id, 'local');
        if ($path === false) {
            return back()->withErrors(['file' => 'The file could not be stored. Try again.'], 'documentUpload')->withInput();
        }
        $current = Document::where('worker_id', $worker->id)->where('type', $data['type'])->max('version');
        DB::transaction(function () use ($r, $worker, $data, $version, $file, $path, $current) {
            $doc = Document::create(['worker_id' => $worker->id, 'token_id' => $worker->token_id, 'type' => $data['type'], 'version' => $version, 'original_name' => $file->getClientOriginalName(), 'path' => $path, 'mime_type' => $file->getMimeType(), 'size' => $file->getSize(), 'uploaded_by' => $r->user()->id]);
            // IDs, type and version only: original file names can contain the worker's name.
            $action = $current === null ? 'upload-document' : 'replace-document';
            $audit = AuditService::record($action, 'documents', $doc, $current === null ? [] : ['version' => $current], ['worker_id' => $worker->id, 'type' => $data['type'], 'version' => $version]);
            WorkerHistoryService::recordDocument($worker, $audit, $action, $data['type'], $current === null ? null : 'v'.$current, 'v'.$version);
        });

        $label = Worker::DOCUMENT_TYPES[$data['type']];

        return redirect()->to(route('workers.show', $worker).'#documents')->with('success', $version === 1 ? $label.' uploaded.' : $label.' replaced (version '.$version.').');
    }

    /**
     * Remove a worker document: every version of that type is hidden (soft-deleted).
     * Rows and stored files are kept, so a removal can be undone from the database.
     */
    public function destroy(Request $r, Worker $worker, Document $document)
    {
        abort_unless($document->worker_id === $worker->id, 404);

        $removed = DB::transaction(function () use ($worker, $document) {
            $versions = Document::where('worker_id', $worker->id)->where('type', $document->type)->lockForUpdate()->get();
            foreach ($versions as $version) {
                $version->delete();
                $audit = AuditService::record('remove-document', 'documents', $version, ['worker_id' => $worker->id, 'type' => $version->type, 'version' => $version->version]);
            }
            if ($versions->isNotEmpty()) {
                $latest = $versions->max('version');
                WorkerHistoryService::recordDocument($worker, $audit, 'remove-document', $document->type, 'v'.$latest.($versions->count() > 1 ? ' (+'.($versions->count() - 1).' earlier)' : ''), 'removed');
            }

            return $versions->count();
        });

        $label = Worker::DOCUMENT_TYPES[$document->type] ?? ucwords(str_replace('-', ' ', $document->type));

        return redirect()->to(route('workers.show', $worker).'#documents')->with('success', $label.' removed'.($removed > 1 ? ' (all '.$removed.' versions)' : '').'.');
    }

    public function storeToken(StoreTokenDocumentRequest $request, Token $token): RedirectResponse
    {
        $data = $request->validated();
        $this->saveTokenDocument($request, $token);

        return back()->with('success', ucwords(str_replace('-', ' ', $data['type'])).' uploaded.');
    }

    public function updateToken(StoreTokenDocumentRequest $request, Token $token, Document $document): RedirectResponse
    {
        abort_unless($document->token_id === $token->id && $document->worker_id === null, 404);

        $data = $request->validated();
        abort_unless($document->type === $data['type'], 422);

        $newVersion = $this->saveTokenDocument($request, $token, $document);

        return back()->with('success', ucwords(str_replace('-', ' ', $data['type'])).' updated to version '.$newVersion->version.'.');
    }

    private function saveTokenDocument(StoreTokenDocumentRequest $request, Token $token, ?Document $document = null): Document
    {
        $storedPath = null;

        try {
            return DB::transaction(function () use ($request, $token, $document, &$storedPath): Document {
                $token = Token::query()->withDrafts()->whereKey($token->id)->lockForUpdate()->firstOrFail();
                Gate::authorize('uploadDocuments', $token);
                $data = $request->validated();
                $replaced = null;
                $collectionKey = (string) Str::uuid();
                $version = 1;

                if ($document !== null) {
                    $document = $token->documents()->whereNull('worker_id')->findOrFail($document->id);
                    abort_unless($document->type === $data['type'], 422);
                    $collectionKey = $document->collection_key ?? $collectionKey;
                    if ($document->collection_key === null) {
                        $token->documents()->whereNull('worker_id')->where('type', $document->type)
                            ->whereNull('collection_key')->update(['collection_key' => $collectionKey]);
                    }
                    $replaced = $token->documents()->where('collection_key', $collectionKey)
                        ->orderByDesc('version')->orderByDesc('id')->first();
                    $version = (Document::withTrashed()->where('token_id', $token->id)->where('collection_key', $collectionKey)->max('version') ?? 0) + 1;
                } elseif ($data['type'] === 'demand-letter' && $token->documents()->whereNull('worker_id')->where('type', 'demand-letter')->exists()) {
                    throw ValidationException::withMessages(['file' => 'This token already has a demand letter. Upload a new version of the existing letter instead.']);
                }

                $file = $request->file('file');
                $path = $file->store('documents/tokens/'.$token->id, 'local');
                if ($path === false) {
                    throw ValidationException::withMessages(['file' => 'The file could not be stored. Try again.']);
                }
                $storedPath = $path;
                $newVersion = Document::create([
                    'token_id' => $token->id, 'type' => $data['type'], 'collection_key' => $collectionKey, 'version' => $version,
                    'original_name' => $file->getClientOriginalName(), 'path' => $path,
                    'mime_type' => $file->getMimeType(), 'size' => $file->getSize(), 'uploaded_by' => $request->user()->id,
                ]);
                if (array_key_exists('portal_notes', $data)) {
                    $token->update(['portal_notes' => $data['portal_notes'], 'updated_by' => $request->user()->id]);
                }
                if (! $token->is_draft) {
                    TokenJourneyService::recordDocument($token, $newVersion, $request->user(), $replaced, $data['portal_notes'] ?? null);
                }
                AuditService::record('upload-document', 'documents', $newVersion);

                return $newVersion;
            });
        } catch (Throwable $exception) {
            if ($storedPath !== null) {
                Storage::disk('local')->delete($storedPath);
            }

            throw $exception;
        }
    }

    public function download(Document $document)
    {
        abort_unless(auth()->user()->hasAnyRole('super-admin', 'administrator', 'data-entry', 'viewer'), 403);
        $this->authorizeStaffAccess(auth()->user(), $document);
        AuditService::record('download-document', 'documents', $document);

        return Storage::disk('local')->download($document->path, $document->original_name);
    }

    public function preview(Request $request, Document $document): StreamedResponse
    {
        abort_unless($request->user()->hasAnyRole('super-admin', 'administrator', 'data-entry', 'viewer'), 403);
        $this->authorizeStaffAccess($request->user(), $document);
        abort_unless(
            $document->mime_type === 'application/pdf' || in_array($document->mime_type, ['image/jpeg', 'image/png'], true),
            404,
        );
        abort_unless(Storage::disk('local')->exists($document->path), 404);

        if ($document->isRestricted()) {
            AuditService::record('preview-document', 'documents', $document);
        }

        return Storage::disk('local')->response(
            $document->path,
            $document->original_name,
            ['Content-Type' => $document->mime_type, 'X-Content-Type-Options' => 'nosniff'],
        );
    }

    /**
     * Portal drafts stay private to their agency or company until submitted, and passport and
     * wage-record files are open only to administrators among staff.
     */
    private function authorizeStaffAccess(User $user, Document $document): void
    {
        abort_if($document->token_id !== null && ! Token::withTrashed()->whereKey($document->token_id)->exists(), 404);
        abort_if($document->isRestricted() && ! $user->isAdmin(), 403);
    }
}
