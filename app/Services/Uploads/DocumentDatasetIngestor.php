<?php

declare(strict_types=1);

namespace App\Services\Uploads;

use App\Models\UploadedDataset;
use App\Services\Authorization\AccessControlService;
use App\Services\RAG\RAGService;
use Illuminate\Support\Facades\Storage;

/**
 * Загруженный .doc/.docx → база знаний.
 *
 * Числа из текстового документа посчитать нечем — это не таблица, —
 * поэтому вместо витрины он уходит в тот же механизм, что и регламенты:
 * RAGService режет текст на кусочки, считает эмбеддинги и ищет по смыслу.
 *
 * Категория — своя на каждый документ (upload:{id}), а не общая
 * «knowledge_base»: иначе поиск по регламентам магазина начал бы находить
 * куски чужого личного файла, и наоборот.
 */
final class DocumentDatasetIngestor
{
    public function __construct(
        private readonly DocumentTextExtractor $extractor,
        private readonly RAGService $rag,
    ) {}

    public function ingest(UploadedDataset $dataset): void
    {
        $absolutePath = Storage::disk((string) config('uploads.disk'))->path($dataset->storage_path);
        $text = $this->extractor->extract($absolutePath, $dataset->extension);
        $category = 'upload:'.$dataset->id;

        $this->rag->indexDocument(
            title: $dataset->original_name,
            content: $text,
            category: $category,
            metadata: [
                'created_by' => $dataset->user_id,
                'uploaded_dataset_id' => $dataset->id,
                // Личный файл читает только владелец. Область по умолчанию —
                // общая база знаний, и файл одного пользователя находился
                // поиском у любого другого.
                'access_scope' => AccessControlService::PRIVATE_SCOPE,
            ],
        );

        $dataset->update([
            'status' => 'ready',
            'rag_category' => $category,
            'error_message' => null,
        ]);
    }
}
