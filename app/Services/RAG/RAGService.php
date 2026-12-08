<?php

declare(strict_types=1);

namespace App\Services\RAG;

use App\Contracts\LLMDriver;
use App\Exceptions\LlmConnectionException;
use App\Models\Document;
use App\Models\DocumentChunk;
use App\Models\User;
use App\Services\Authorization\AccessControlService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * RAG (Retrieval-Augmented Generation) Service.
 *
 * ТЗ v2.1 — Section 4.4: Module "Текстовая база знаний"
 * F4.1: Indexing internal regulations, instructions, FAQ (up to 100 documents)
 * F4.2: Semantic search with source attribution
 * F4.3: Answers to "How to process a return?", "VIP customer policy?"
 */
final class RAGService
{
    private const SIMILARITY_THRESHOLD = 0.75;

    private const MAX_CHUNKS = 5;

    private const CHUNK_SIZE = 512;

    /**
     * Сколько фрагментов читается из базы за раз при поиске.
     *
     * Похожесть считается по всем фрагментам, но держать их все в памяти
     * незачем: страница читается, сравнивается и забывается.
     */
    private const SCAN_PAGE = 500;

    /**
     * Сколько фрагментов перебора считается нормой.
     *
     * База знаний по ТЗ — до сотни документов, это тысячи фрагментов,
     * и перебор по ним в PHP занимает доли секунды. Если их станет
     * заметно больше, перебор перестанет быть бесплатным, и об этом
     * нужно узнать из журнала, а не из жалобы на медленный чат.
     */
    private const SCAN_WARN_AT = 20000;

    public function __construct(
        private readonly LLMDriver $llm,
    ) {}

    /**
     * Index a document for semantic search.
     *
     * @param  string  $title  Document title
     * @param  string  $content  Document content
     * @param  string  $category  Document category
     * @param  array<string, mixed>  $metadata  Additional metadata
     */
    /**
     * Index a document for semantic search.
     *
     * Запись идёт одной сделкой: либо документ проиндексирован целиком,
     * либо в базе не остаётся ничего. Наполовину проиндексированный
     * документ — худший исход из возможных: он числится в списке, выглядит
     * готовым, а находится лишь той частью, которую успели векторизовать.
     * Отличить его от целого можно только сверкой векторов вручную.
     *
     * @param  string  $title  Document title
     * @param  string  $content  Document content
     * @param  string  $category  Document category
     * @param  array<string, mixed>  $metadata  Additional metadata
     *
     * @throws LlmConnectionException если модель векторизации недоступна
     */
    public function indexDocument(string $title, string $content, string $category = 'general', array $metadata = []): Document
    {
        $chunks = $this->chunkText($content);

        $document = DB::transaction(function () use ($title, $content, $category, $metadata, $chunks): Document {
            $document = Document::create([
                'title' => $title,
                'content' => $content,
                'category' => $category,
                'access_scope' => $metadata['access_scope'] ?? 'knowledge_base',
                'created_by' => $metadata['created_by'] ?? null,
                'metadata' => $metadata,
                'chunks_count' => count($chunks),
            ]);

            foreach ($chunks as $i => $chunk) {
                // Исключение отсюда отменяет сделку целиком — и это
                // намеренно. Прежде драйвер возвращал вектор из нулей,
                // он молча сохранялся, и документ навсегда оставался
                // ненаходимым: похожесть нулевого вектора с любым
                // запросом равна нулю, а ошибки не было нигде.
                $embedding = $this->llm->embed($chunk);

                $document->chunks()->create([
                    'index' => $i,
                    'content' => $chunk,
                    'embedding' => $embedding,
                ]);
            }

            return $document;
        });

        Log::info('Document indexed', [
            'id' => $document->id,
            'title' => $title,
            'chunks' => count($chunks),
        ]);

        return $document;
    }

    /**
     * Search for relevant document chunks.
     *
     * @param  string  $query  The search query
     * @param  string|null  $category  Filter by category
     * @param  int  $limit  Maximum results
     * @param  User|null  $reader  Кто читает: документы вне его прав не ищутся. Без читателя
     *                             (консоль, очередь) — поиск по всем, как и раньше.
     * @return array<int, array{content: string, document_title: string, document_id: int, score: float, source: string}>
     */
    public function search(string $query, ?string $category = null, int $limit = 5, ?User $reader = null): array
    {
        // Чтение деградирует мягко, запись падает закрыто — и различие
        // здесь намеренное. Недоступная база знаний посреди разговора не
        // должна ронять ответ о продажах: агент просто не найдёт регламент
        // и скажет об этом. А вот записать документ, которого потом не
        // найти, нельзя ни при каких обстоятельствах — см. indexDocument().
        try {
            $queryEmbedding = $this->llm->embed($query);
        } catch (LlmConnectionException $e) {
            Log::warning('RAG search: модель векторизации недоступна', [
                'query' => mb_substr($query, 0, 100),
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        // Пустой или нулевой вектор оставлен проверкой на случай другого
        // драйвера: контракт обязывает бросать исключение, но поиск не
        // должен зависеть от того, что все реализации его соблюдают.
        if (empty($queryEmbedding) || array_sum($queryEmbedding) === 0.0) {
            Log::warning('RAG search: embedding model unavailable', [
                'query' => mb_substr($query, 0, 100),
            ]);

            return [];
        }

        // Поиск по базе знаний не работал вовсе — из-за двух ошибок подряд,
        // и обе прятались за одним и тем же ответом пользователю.
        //
        // Первая: построитель запроса писался в ту же переменную $query,
        // что и строка поиска, и журналирование ниже звало substr() уже
        // по объекту — TypeError на каждом вызове.
        //
        // Вторая: строки собирались моделью Document, у которой поля
        // embedding нет, и вектор доезжал до сравнения строкой JSON — снова
        // TypeError, теперь на первом же найденном фрагменте. Разбор вектора
        // объявлен на DocumentChunk, от него и надо строить запрос.
        //
        // Пользователь ни того, ни другого не видел: инструмент возвращал
        // ошибку, агент отступал к общему пути, и вопрос «как оформить
        // возврат товара» получал ответ «я не понял, что именно посчитать».
        $chunkQuery = DocumentChunk::query()
            ->join('documents', 'documents.id', '=', 'document_chunks.document_id');

        if ($category) {
            $chunkQuery->where('documents.category', $category);
        }

        // Область доступа проверяется здесь, до сравнения векторов: закрытый
        // фрагмент не должен даже попасть в перебор, иначе его название
        // останется в журнале и в оценках релевантности.
        app(AccessControlService::class)->restrictToReadableDocuments($chunkQuery, $reader);

        // Сравниваются ВСЕ фрагменты, а обрезка идёт после сортировки.
        //
        // Прежде было наоборот: из базы брались $limit * 2 фрагментов
        // БЕЗ какого-либо порядка, и похожесть считалась уже по ним. То есть
        // вопрос сравнивался с десятью произвольными кусками — теми, что
        // СУБД вернула первыми, — а не с самыми близкими. Нужный фрагмент
        // находился, только если случайно оказывался в начале выборки.
        //
        // Это та же ошибка, что «усечение до агрегата»: отбор выполнялся
        // раньше вычисления, по которому и следовало отбирать. Снаружи она
        // неотличима от пустой базы знаний — инструмент честно отвечал
        // «документов по этому вопросу нет».
        //
        // Чтение идёт страницами, а не одним get(): база знаний рассчитана
        // на сотню документов, но памяти это не должно стоить пропорционально
        // её размеру.
        $results = [];
        $examined = 0;

        $rows = $chunkQuery->select(
            'document_chunks.content',
            'document_chunks.embedding',
            'documents.title as document_title',
            'documents.id as document_id',
            'document_chunks.id as chunk_id',
        )->lazyById(self::SCAN_PAGE, 'document_chunks.id', 'chunk_id');

        foreach ($rows as $chunk) {
            $examined++;
            $score = $this->cosineSimilarity($queryEmbedding, $chunk->embedding ?? []);

            if ($score >= self::SIMILARITY_THRESHOLD) {
                $results[] = [
                    'content' => $chunk->content,
                    'document_title' => $chunk->document_title,
                    'document_id' => $chunk->document_id,
                    'score' => $score,
                    'source' => "{$chunk->document_title} (раздел: {$chunk->document_id})",
                ];
            }
        }

        // Sort by score descending
        usort($results, fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        // Полный перебор рассчитан на сотню документов (ТЗ 4.4, F4.1).
        // Если база выросла настолько, что перебор стал заметен, это должно
        // быть видно в журнале — а не проявиться однажды медленным чатом.
        if ($examined > self::SCAN_WARN_AT) {
            Log::warning('База знаний выросла: поиск перебирает слишком много фрагментов', [
                'chunks' => $examined,
                'threshold' => self::SCAN_WARN_AT,
                'hint' => 'Пора перенести векторы в витрину с cosineDistance() вместо перебора в PHP.',
            ]);
        }

        // Observability: логируем количество результатов и средний score
        Log::debug('RAG search completed', [
            'query' => substr($query, 0, 100),
            'results' => count($results),
            'avg_score' => count($results) > 0
                ? round(array_sum(array_column($results, 'score')) / count($results), 4)
                : 0.0,
        ]);

        return array_slice($results, 0, $limit);
    }

    /**
     * Get context for LLM from relevant documents.
     *
     * @return string The context string to inject into the LLM prompt
     */
    public function getContext(string $query, ?string $category = null): string
    {
        $results = $this->search($query, $category, self::MAX_CHUNKS);

        if (empty($results)) {
            return '';
        }

        $context = "Контекст из базы знаний:\n\n";
        foreach ($results as $result) {
            $context .= "--- Источник: {$result['source']} (релевантность: ".round($result['score'] * 100)."%)\n";
            $context .= "{$result['content']}\n\n";
        }

        return $context;
    }

    /**
     * Calculate cosine similarity between two vectors.
     *
     * @param  array<int, float>  $vec1
     * @param  array<int, float>  $vec2
     */
    private function cosineSimilarity(array $vec1, array $vec2): float
    {
        if (empty($vec1) || empty($vec2)) {
            return 0.0;
        }

        $dotProduct = 0.0;
        $norm1 = 0.0;
        $norm2 = 0.0;

        foreach ($vec1 as $i => $value) {
            $dotProduct += $value * ($vec2[$i] ?? 0.0);
            $norm1 += $value * $value;
        }

        foreach ($vec2 as $value) {
            $norm2 += $value * $value;
        }

        $denominator = sqrt($norm1) * sqrt($norm2);

        if ($denominator < 1e-10) {
            return 0.0;
        }

        return $dotProduct / $denominator;
    }

    /**
     * Split text into chunks for embedding.
     *
     * @return array<int, string>
     */
    private function chunkText(string $text, int $chunkSize = 512): array
    {
        $sentences = preg_split('/(?<=[.!?])\s+/u', $text);
        $chunks = [];
        $currentChunk = '';

        foreach ($sentences as $sentence) {
            if (mb_strlen($currentChunk.$sentence) > $chunkSize && ! empty($currentChunk)) {
                $chunks[] = trim($currentChunk);
                $currentChunk = '';
            }
            $currentChunk .= $sentence.' ';
        }

        if (! empty(trim($currentChunk))) {
            $chunks[] = trim($currentChunk);
        }

        return empty($chunks) ? [$text] : $chunks;
    }

    /**
     * Delete a document and its chunks from the index.
     */
    public function removeDocument(int $documentId): void
    {
        Document::find($documentId)?->chunks()->delete();
        Document::destroy($documentId);

        Log::info('Document removed from index', ['id' => $documentId]);
    }
}
