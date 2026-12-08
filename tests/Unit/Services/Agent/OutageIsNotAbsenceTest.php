<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\TestCase;

/**
 * Отказ источника не должен превращаться в утверждение «такого товара нет».
 *
 * Найдено живым прогоном при остановленном ClickHouse: «Найди товар MILK-00001» отвечалось
 * «В данных нет ни товара, ни категории с названием «MILK-00001»» за 0 секунд, хотя товар лежит
 * в базе. Справочник не отвечал, разбор вопроса принимал это за «не найдено» и отказывал сам.
 */
class OutageIsNotAbsenceTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function namedObjects(): array
    {
        return [
            'article code' => ['Найди товар MILK-00001'],
            'product by name' => ['Сколько стоит товар Простокваша'],
            'category' => ['Какая выручка по категории Молочные продукты'],
        ];
    }

    #[DataProvider('namedObjects')]
    public function test_an_unreachable_assortment_is_not_reported_as_a_missing_object(string $question): void
    {
        $planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver(FakeAssortment::unavailable()),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
        );

        $this->assertNull(
            $planner->missingEntity($question),
            'При недоступном справочнике отказывать «такого объекта нет» нечем.',
        );
    }

    public function test_a_really_missing_object_is_still_refused_when_the_assortment_answers(): void
    {
        $planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver(new FakeAssortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
        );

        $this->assertNotNull($planner->missingEntity('Какая выручка по товару Вувузела'));
    }

    public function test_the_resolver_tells_unreachable_from_not_found(): void
    {
        $down = new SubjectResolver(FakeAssortment::unavailable());
        $this->assertNull($down->resolve('сколько стоит товар лимонад'));
        $this->assertTrue($down->lookupWasUnavailable());

        $up = new SubjectResolver(new FakeAssortment);
        $this->assertNull($up->resolve('расскажи про вувузелы'));
        $this->assertFalse($up->lookupWasUnavailable());
    }
}
