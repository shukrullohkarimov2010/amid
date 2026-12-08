<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Services\Authorization\AccessControlService;
use App\Services\RAG\RAGService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DocumentController extends Controller
{
    public function __construct(
        private readonly RAGService $rag,
        private readonly AccessControlService $accessControl,
    ) {}

    /**
     * List indexed documents.
     */
    public function index(Request $request): JsonResponse
    {
        if (! $this->accessControl->canAccessModule($request->user(), 'knowledge_base')) {
            return response()->json(['error' => __('Access denied')], 403);
        }

        $query = Document::select('id', 'title', 'category', 'access_scope', 'chunks_count', 'created_at')
            ->orderByDesc('created_at');

        // В списке только то, что читатель вправе открыть: закрытый документ
        // не должен светиться ни названием, ни числом фрагментов.
        $this->accessControl->restrictToReadableDocuments($query, $request->user());

        $documents = $query->paginate(20);

        return response()->json($documents);
    }

    /**
     * Index a new document.
     */
    public function store(Request $request): JsonResponse
    {
        if (! $this->accessControl->canAccessModule($request->user(), 'knowledge_base')) {
            return response()->json(['error' => __('Access denied')], 403);
        }

        if (! $request->user()->can('manage_documents')) {
            return response()->json(['error' => __('Access denied')], 403);
        }

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'content' => ['required', 'string', 'min:1'],
            'category' => ['sometimes', 'string', 'max:100'],
            'access_scope' => ['sometimes', 'string', 'max:100'],
            'metadata' => ['sometimes', 'array'],
        ]);

        try {
            $document = $this->rag->indexDocument(
                title: $validated['title'],
                content: $validated['content'],
                category: $validated['category'] ?? 'general',
                metadata: array_merge($validated['metadata'] ?? [], [
                    'access_scope' => $validated['access_scope'] ?? 'knowledge_base',
                    'created_by' => $request->user()->id,
                ]),
            );

            return response()->json([
                'message' => __('Document indexed successfully'),
                'document' => [
                    'id' => $document->id,
                    'title' => $document->title,
                    'category' => $document->category,
                    'chunks_count' => $document->chunks_count,
                ],
            ], 201);
        } catch (\Throwable $e) {
            return response()->json([
                'error' => __('Failed to index document'),
                'message' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Show a document.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        if (! $this->accessControl->canAccessModule($request->user(), 'knowledge_base')) {
            return response()->json(['error' => __('Access denied')], 403);
        }

        $document = Document::with('chunks')->find($id);

        // Чужой закрытый документ неотличим от несуществующего: ответ 404,
        // а не 403, иначе по коду ответа перебирались бы чужие идентификаторы.
        if (! $document || ! $this->accessControl->canReadDocument($request->user(), $document)) {
            return response()->json(['error' => __('Document not found')], 404);
        }

        return response()->json([
            'id' => $document->id,
            'title' => $document->title,
            'content' => $document->content,
            'category' => $document->category,
            'chunks_count' => $document->chunks_count,
            'chunks' => $document->chunks->map(fn ($chunk) => [
                'index' => $chunk->index,
                'content' => $chunk->content,
            ]),
            'metadata' => $document->metadata,
            'created_at' => $document->created_at,
        ]);
    }

    /**
     * Delete a document.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        if (! $this->accessControl->canAccessModule($request->user(), 'knowledge_base')) {
            return response()->json(['error' => __('Access denied')], 403);
        }

        if (! $request->user()->can('manage_documents')) {
            return response()->json(['error' => __('Access denied')], 403);
        }

        $target = Document::find($id);

        if ($target !== null && ! $this->accessControl->canReadDocument($request->user(), $target)) {
            return response()->json(['error' => __('Document not found')], 404);
        }

        try {
            $this->rag->removeDocument($id);

            return response()->json(['message' => __('Document deleted')]);
        } catch (\Throwable $e) {
            return response()->json([
                'error' => __('Failed to delete document'),
            ], 500);
        }
    }
}
