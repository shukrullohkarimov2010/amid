<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\TestCase;

/**
 * Названный объект, которого в витрине нет, не пропадает из вопроса молча.
 *
 * Найдено живой проверкой перед передачей: «сколько мы продали Квантовый тостер 9000
 * в октябре» и «выручка магазина Walmart Нью-Йорк» отвечались итогом по всей витрине —
 * настоящим числом не о том, о чём спросили. Для остатков и для «по товару X» отказ
 * работал: слово-указатель вида объекта в вопросе было, а здесь его нет или имя
 * написано латиницей.
 */
final class NamedObjectIsNeverDroppedTest extends TestCase
{
    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-31');

        $assortment = new FakeAssortment;

        $this->planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver($assortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
            warehouses: new WarehouseResolver($assortment),
            martIsTheSource: static fn (): bool => true,
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @return array<string, array{string, string}> */
    public static function namesThatAreNotInTheData(): array
    {
        return [
            'товар без слова «товар»' => ['Сколько мы продали Квантовый тостер 9000 в октябре?', 'Квантовый тостер 9000'],
            'то же в нижнем регистре вопроса' => ['сколько мы продали Квантовый тостер 9000 в октябре', 'Квантовый тостер 9000'],
            'цена' => ['сколько стоит Хрустальный дракон', 'Хрустальный дракон'],
            'выручка по названию' => ['какая выручка по Квазар-Омега за октябрь', 'Квазар-Омега'],
            'магазин латиницей' => ['Какая выручка у магазина Walmart Нью-Йорк за ноябрь?', 'Walmart'],
            'продажи магазина латиницей' => ['Покажи продажи магазина Walmart Нью-Йорк', 'Walmart'],
        ];
    }

    #[DataProvider('namesThatAreNotInTheData')]
    public function test_an_unknown_name_is_refused_instead_of_answered_with_the_total(string $question, string $name): void
    {
        $this->assertSame($name, $this->planner->missingEntity($question));
        $this->assertSame([], $this->planner->planAll($question), 'Вопрос получил план, и ответ придёт итогом по всей витрине.');
    }

    /** @return array<string, array{string}> */
    public static function questionsThatNameNothingMissing(): array
    {
        return [
            'без названия' => ['сколько мы продали в октябре'],
            'настоящий товар' => ['сколько мы продали Молоко Простоквашино в октябре'],
            'настоящая категория' => ['сколько мы продали Лимонад в октябре'],
            'настоящий магазин' => ['выручка Гипермаркет Север за октябрь'],
            'месяц с заглавной' => ['выручка Октябрь 2026'],
            'аббревиатура' => ['выручка по ABC за октябрь'],
        ];
    }

    #[DataProvider('questionsThatNameNothingMissing')]
    public function test_a_question_without_a_missing_name_is_still_answered(string $question): void
    {
        $this->assertNull($this->planner->missingEntity($question), "«{$question}» отвергнут напрасно");
        $this->assertNotSame([], $this->planner->planAll($question), "«{$question}» остался без плана");
    }
}
