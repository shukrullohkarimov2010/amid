<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Contracts\ProvidesDocuments;
use App\Contracts\SourceAgnostic;
use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\RAG\RAGService;
use App\Services\Uploads\ActiveSourceResolver;

/**
 * Tool for knowledge base queries.
 *
 * ТЗ v2.1 — Section 4.4: Module "Текстовая база знаний"
 * F4.1: Indexing internal regulations, instructions, FAQ
 * F4.2: Semantic search with source attribution
 * F4.3: Answers to "How to process a return?", "VIP customer policy?"
 */
final class KnowledgeBaseTool extends BaseTool implements ProvidesDocuments, SourceAgnostic
{
    protected string $permission = 'module.knowledge_base';

    public function __construct(
        private readonly RAGService $rag,
    ) {}

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'search_knowledge_base',
            description: 'Search the company knowledge base for policies, instructions, and FAQ. '
                .'Use this to answer questions like "How to process a return?" or "VIP customer policy?" '
                .'Always cite the source document in your response.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'query' => [
                        'type' => 'string',
                        'description' => 'Search query for the knowledge base',
                    ],
                    'category' => [
                        'type' => 'string',
                        'description' => 'Filter by document category',
                    ],
                ],
                'required' => ['query'],
            ],
            requireAuth: true,
            requiredPermissions: ['module.knowledge_base'],
            // База знаний возвращает текст документов и оценки релевантности,
            // а не учётные показатели.
            returnsAuthoritativeNumbers: false,
        );
    }

    public function execute(array $arguments, ?User $user = null): array
    {
        $query = $arguments['query'] ?? '';
        $category = $arguments['category'] ?? null;

        if (empty(trim($query))) {
            return $this->error('Не указана строка поиска (query).', 'invalid_query');
        }

        $results = $this->rag->search($query, $category, 5, $user);

        if (empty($results)) {
            // Пока выбран файл-таблица, вопрос о числах — не к базе знаний: на такой пустой ответ модель
            // отвечала «у меня нет инструмента», хотя инструмент файла рядом.
            $dataset = $user !== null ? app(ActiveSourceResolver::class)->active($user) : null;

            return $this->success(
                data: [],
                message: $dataset !== null && $dataset->isTabular()
                    ? __('В базе знаний ответа нет. Числа и сравнения по выбранному файлу считает инструмент query_uploaded_file: вызови его (показатель, разрез, отбор, сортировка).')
                    : __('No relevant documents found in the knowledge base.'),
            );
        }

        return $this->success(
            data: [
                'results' => $results,
                'total_found' => count($results),
            ],
            message: __('Found :count relevant document(s)', ['count' => count($results)]),
        );
    }
}
