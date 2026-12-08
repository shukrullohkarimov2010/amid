<?php

namespace Tests\Unit\Services\RAG;

use App\Contracts\LLMDriver;
use App\Exceptions\LlmConnectionException;
use App\Models\Document;
use App\Models\DocumentChunk;
use App\Services\RAG\RAGService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RAGServiceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Поиск с рабочей моделью встраивания обязан доходить до конца.
     *
     * Здесь строка поиска перезаписывалась Eloquent-построителем, и на выходе
     * журналирование звало substr() уже по объекту — поиск падал с TypeError
     * при КАЖДОМ вызове с непустым embedding. Оба существовавших теста
     * проверяли ровно тот случай, когда до этой строки дело не доходит:
     * модель недоступна, ранний выход. Пользователь видел не ошибку, а
     * «я не понял, что именно посчитать» — база знаний не работала вовсе.
     */
    public function test_search_returns_a_matching_chunk(): void
    {
        $embedding = array_fill(0, 8, 0.0);
        $embedding[0] = 1.0;

        $llm = $this->createMock(LLMDriver::class);
        $llm->method('embed')->willReturn($embedding);

        $document = Document::query()->create([
            'title' => 'Политика возврата',
            'content' => 'Возврат оформляется заявлением покупателя.',
            'category' => 'policy',
        ]);

        DocumentChunk::query()->create([
            'document_id' => $document->id,
            'content' => 'Возврат оформляется заявлением покупателя.',
            'embedding' => $embedding,
            'index' => 0,
        ]);

        $results = (new RAGService($llm))->search('как оформить возврат');

        $this->assertCount(1, $results);
        $this->assertSame('Политика возврата', $results[0]['document_title']);
    }

    /**
     * Пустая база — это пустой результат, а не исключение: инструмент
     * обязан ответить «документа нет», и ответ пользователю зависит
     * именно от этого.
     */
    public function test_an_empty_knowledge_base_returns_no_results(): void
    {
        $embedding = array_fill(0, 8, 0.0);
        $embedding[0] = 1.0;

        $llm = $this->createMock(LLMDriver::class);
        $llm->method('embed')->willReturn($embedding);

        $this->assertSame([], (new RAGService($llm))->search('как оформить возврат'));
    }

    /**
     * Нужный фрагмент находится, даже если он далеко не первый в базе.
     *
     * Это и был главный дефект поиска: из базы брались $limit * 2 фрагментов
     * БЕЗ всякого порядка, и похожесть считалась уже по ним. Вопрос
     * сравнивался с десятью произвольными кусками — теми, что СУБД вернула
     * первыми, — а подходящий находился лишь по случайности.
     *
     * Снаружи это неотличимо от пустой базы: инструмент честно отвечает
     * «документов по этому вопросу нет», и никакая проверка такого ответа
     * не ловит — проверять в нём нечего.
     *
     * Здесь подходящий фрагмент кладётся ПОСЛЕДНИМ, после трёх десятков
     * посторонних. До исправления тест не проходил.
     */
    public function test_a_matching_chunk_is_found_even_when_it_is_not_among_the_first_rows(): void
    {
        $queryVector = [1.0, 0.0, 0.0, 0.0];
        // Ортогональный вектор: похожесть с запросом равна нулю.
        $unrelatedVector = [0.0, 1.0, 0.0, 0.0];

        $llm = $this->createMock(LLMDriver::class);
        $llm->method('embed')->willReturn($queryVector);

        $noise = Document::query()->create([
            'title' => 'Посторонний документ',
            'content' => 'Текст, не относящийся к вопросу.',
            'category' => 'policy',
        ]);

        for ($i = 0; $i < 30; $i++) {
            DocumentChunk::query()->create([
                'document_id' => $noise->id,
                'content' => "Посторонний фрагмент {$i}",
                'embedding' => $unrelatedVector,
                'index' => $i,
            ]);
        }

        $wanted = Document::query()->create([
            'title' => 'Политика возврата',
            'content' => 'Возврат оформляется заявлением покупателя.',
            'category' => 'policy',
        ]);

        DocumentChunk::query()->create([
            'document_id' => $wanted->id,
            'content' => 'Возврат оформляется заявлением покупателя.',
            'embedding' => $queryVector,
            'index' => 0,
        ]);

        $results = (new RAGService($llm))->search('как оформить возврат');

        $this->assertNotEmpty($results, 'подходящий фрагмент не найден — поиск снова обрезает выборку до сравнения');
        $this->assertSame('Политика возврата', $results[0]['document_title']);
        $this->assertEqualsWithDelta(1.0, $results[0]['score'], 0.001);
    }

    /**
     * Результат отсортирован по убыванию похожести, а предел применяется
     * ПОСЛЕ сортировки — иначе в ответ попадут не лучшие совпадения,
     * а первые попавшиеся из прошедших порог.
     */
    public function test_the_limit_keeps_the_best_matches_not_the_first_ones(): void
    {
        $queryVector = [1.0, 0.0];

        $llm = $this->createMock(LLMDriver::class);
        $llm->method('embed')->willReturn($queryVector);

        $document = Document::query()->create([
            'title' => 'Регламент',
            'content' => 'Текст регламента.',
            'category' => 'policy',
        ]);

        // Сначала кладутся совпадения послабее, лучшее — последним.
        $vectors = [
            [0.80, 0.60],   // похожесть 0,80
            [0.85, 0.53],   // 0,85
            [0.90, 0.44],   // 0,90
            [1.00, 0.00],   // 1,00 — лучшее, и оно последнее в базе
        ];

        foreach ($vectors as $i => $vector) {
            DocumentChunk::query()->create([
                'document_id' => $document->id,
                'content' => "Фрагмент {$i}",
                'embedding' => $vector,
                'index' => $i,
            ]);
        }

        $results = (new RAGService($llm))->search('вопрос', null, 2);

        $this->assertCount(2, $results);
        $this->assertSame('Фрагмент 3', $results[0]['content'], 'лучшее совпадение обязано быть первым');
        $this->assertGreaterThan($results[1]['score'], $results[0]['score']);
    }

    /**
     * Документ, который не удалось векторизовать целиком, не остаётся
     * в базе наполовину.
     *
     * Наполовину проиндексированный документ — худший исход: он числится
     * в списке, выглядит готовым, а находится лишь той частью, которую
     * успели векторизовать. Отличить его от целого можно только сверкой
     * векторов вручную.
     */
    public function test_a_document_that_could_not_be_indexed_leaves_nothing_behind(): void
    {
        $llm = $this->createMock(LLMDriver::class);

        // Первый фрагмент векторизуется, на втором модель отваливается —
        // самый коварный случай: часть работы уже сделана.
        $llm->method('embed')->willReturnOnConsecutiveCalls(
            [1.0, 0.0],
            $this->throwException(LlmConnectionException::embeddingFailed('модель не отвечает')),
        );

        $longText = str_repeat('Возврат оформляется заявлением покупателя. ', 40);

        try {
            (new RAGService($llm))->indexDocument('Политика возврата', $longText, 'policy');
            $this->fail('индексация должна была прерваться исключением');
        } catch (LlmConnectionException) {
            // Так и задумано.
        }

        $this->assertSame(0, Document::query()->count(), 'документ остался в базе после неудачной индексации');
        $this->assertSame(0, DocumentChunk::query()->count(), 'фрагменты остались в базе после неудачной индексации');
    }

    /** Удачная индексация сохраняет документ и все его фрагменты. */
    public function test_a_successful_indexing_stores_the_document_with_its_chunks(): void
    {
        $llm = $this->createMock(LLMDriver::class);
        $llm->method('embed')->willReturn([1.0, 0.0]);

        $document = (new RAGService($llm))->indexDocument(
            'Политика возврата',
            'Возврат оформляется заявлением покупателя.',
            'policy',
        );

        $this->assertSame(1, Document::query()->count());
        $this->assertGreaterThan(0, DocumentChunk::query()->where('document_id', $document->id)->count());
    }

    public function test_graceful_degradation_when_embedding_unavailable(): void
    {
        // Mock LLM driver that returns empty embedding (model unavailable)
        $llm = $this->createMock(LLMDriver::class);
        $llm->method('embed')->willReturn([]);

        $service = new RAGService($llm);

        $results = $service->search('тестовый запрос');

        $this->assertSame([], $results);
    }

    public function test_graceful_degradation_when_embedding_is_zeros(): void
    {
        // Mock LLM driver that returns zeroed embedding (failed embed)
        $llm = $this->createMock(LLMDriver::class);
        $llm->method('embed')->willReturn(array_fill(0, 768, 0.0));

        $service = new RAGService($llm);

        $results = $service->search('тестовый запрос');

        $this->assertSame([], $results);
    }
}
