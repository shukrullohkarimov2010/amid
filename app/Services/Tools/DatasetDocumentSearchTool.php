<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Contracts\OperatesOnUploadedDataset;
use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\RAG\RAGService;
use App\Services\Uploads\ActiveSourceResolver;

/**
 * Поиск по загруженному .doc/.docx — тем же способом, что и по регламентам.
 *
 * Категория закрывает поиск до одного документа (upload:{id}): без неё
 * RAGService::search искал бы по общей базе знаний вперемешку с личным
 * файлом пользователя, и результат смешивал бы две разные вещи под одним
 * ответом.
 *
 * Числа здесь не авторитетны (returnsAuthoritativeNumbers: false) — это
 * текст, а не таблица, и посчитать по нему нечего: инструмент цитирует
 * куски документа, а не выдаёт проверенную величину.
 */
final class DatasetDocumentSearchTool extends BaseTool implements OperatesOnUploadedDataset
{
    /** Право на чат, а не на конкретный модуль: документ загрузил сам пользователь. */
    protected string $permission = 'chat.query';

    public function __construct(
        private readonly ActiveSourceResolver $activeSource,
        private readonly RAGService $rag,
    ) {}

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'search_uploaded_document',
            description: 'Поиск по смыслу в загруженном пользователем документе (.doc/.docx). '
                .'Отвечает на вопросы о содержании файла. Числа из документа не авторитетны — '
                .'это текст, а не таблица, и точный счёт по нему невозможен.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'query' => [
                        'type' => 'string',
                        'description' => 'О чём спрашивают в документе.',
                    ],
                ],
                'required' => ['query'],
            ],
            requiredPermissions: ['chat.query'],
            returnsAuthoritativeNumbers: false,
        );
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function execute(array $arguments, ?User $user = null): array
    {
        $dataset = $user !== null ? $this->activeSource->active($user) : null;

        if ($dataset === null || ! $dataset->isDocument() || $dataset->rag_category === null) {
            return $this->error('Активный документ не найден.', 'no_active_dataset');
        }

        $query = trim((string) ($arguments['query'] ?? ''));

        if ($query === '') {
            return $this->error('Не указана строка поиска (query).', 'invalid_query');
        }

        $results = $this->rag->search($query, $dataset->rag_category, 5, $user);

        if ($results === []) {
            return $this->success(
                data: ['file' => $dataset->original_name, 'results' => []],
                message: 'В документе не нашлось подходящего фрагмента.',
            );
        }

        return $this->success([
            'file' => $dataset->original_name,
            'results' => $results,
            'total_found' => count($results),
        ]);
    }
}
