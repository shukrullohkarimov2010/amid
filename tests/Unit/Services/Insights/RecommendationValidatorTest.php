<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Insights;

use App\Services\Insights\RecommendationValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Рекомендация без основания не показывается (C7): нет любого из семи полей, нет числового основания, находка не
 * проверяема данными или вывод заблокирован — отбрасывается с названной причиной.
 */
final class RecommendationValidatorTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function recommendation(): array
    {
        return [
            'action' => 'Выяснить, почему в магазине ниже выручка, и вернуть уровень базы.',
            'finding_id' => 'F1',
            'evidence' => [['query_id' => 'q-1', 'table' => 'sales', 'filters' => [], 'rows' => 12, 'value' => -500000.0, 'label' => 'изменение к базе']],
            'effect' => ['formula' => 'потеря × доля возврата', 'assumptions' => ['причина устранима'], 'low' => 250000.0, 'high' => 500000.0],
            'confidence' => 'medium',
            'how_to_verify' => ['metric' => 'выручка магазина за 7 дней', 'within_days' => 14],
            'priority' => 1,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function findings(string $class = 'fact'): array
    {
        return [['id' => 'F1', 'class' => $class, 'kind' => 'group_change']];
    }

    public function test_a_complete_recommendation_is_accepted(): void
    {
        $result = (new RecommendationValidator)->filter([$this->recommendation()], $this->findings());

        $this->assertCount(1, $result['accepted']);
        $this->assertSame([], $result['discarded']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function mandatoryFields(): array
    {
        return array_combine(RecommendationValidator::FIELDS, array_map(static fn (string $field): array => [$field], RecommendationValidator::FIELDS));
    }

    #[DataProvider('mandatoryFields')]
    public function test_a_recommendation_missing_any_of_the_seven_fields_is_discarded(string $field): void
    {
        $recommendation = $this->recommendation();
        unset($recommendation[$field]);

        $result = (new RecommendationValidator)->filter([$recommendation], $this->findings());

        $this->assertSame([], $result['accepted']);
        $this->assertCount(1, $result['discarded']);
        $this->assertStringContainsString($field, $result['discarded'][0]['reason']);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function emptyValues(): array
    {
        return [
            'пустое действие' => ['action', '  '],
            'нет доказательств' => ['evidence', []],
            'доказательство без числа' => ['evidence', [['query_id' => 'q-1', 'label' => 'на словах']]],
            'уверенность вне набора' => ['confidence', 'почти точно'],
            'проверка без метрики' => ['how_to_verify', ['metric' => '', 'within_days' => 7]],
            'проверка без срока' => ['how_to_verify', ['metric' => 'выручка', 'within_days' => 0]],
            'срок не целое' => ['how_to_verify', ['metric' => 'выручка', 'within_days' => '7']],
            'нулевой приоритет' => ['priority', 0],
            'эффект без формулы' => ['effect', ['formula' => '', 'assumptions' => ['а'], 'low' => 1.0, 'high' => 2.0]],
            'эффект без допущений' => ['effect', ['formula' => 'ф', 'assumptions' => [], 'low' => 1.0, 'high' => 2.0]],
            'эффект с перевёрнутой вилкой' => ['effect', ['formula' => 'ф', 'assumptions' => ['а'], 'low' => 5.0, 'high' => 2.0]],
            'эффект без вилки' => ['effect', ['formula' => 'ф', 'assumptions' => ['а']]],
        ];
    }

    #[DataProvider('emptyValues')]
    public function test_present_but_empty_fields_do_not_count(string $field, mixed $value): void
    {
        $recommendation = $this->recommendation();
        $recommendation[$field] = $value;

        $result = (new RecommendationValidator)->filter([$recommendation], $this->findings());

        $this->assertSame([], $result['accepted']);
        $this->assertNotSame('', $result['discarded'][0]['reason']);
    }

    public function test_an_effect_may_be_null_when_there_is_no_formula_from_the_data(): void
    {
        $recommendation = $this->recommendation();
        $recommendation['effect'] = null;

        $this->assertCount(1, (new RecommendationValidator)->filter([$recommendation], $this->findings())['accepted']);
    }

    public function test_no_finding_means_no_recommendation(): void
    {
        $result = (new RecommendationValidator)->filter([$this->recommendation()], []);

        $this->assertSame([], $result['accepted']);
        $this->assertStringContainsString('не найдена', $result['discarded'][0]['reason']);
    }

    public function test_an_unverifiable_finding_cannot_be_the_ground_of_a_recommendation(): void
    {
        $result = (new RecommendationValidator)->filter([$this->recommendation()], $this->findings('unverifiable'));

        $this->assertSame([], $result['accepted']);
        $this->assertStringContainsString('не проверяема', $result['discarded'][0]['reason']);
    }

    public function test_a_blocked_conclusion_leaves_no_recommendations_at_all(): void
    {
        $result = (new RecommendationValidator)->filter([$this->recommendation(), $this->recommendation()], $this->findings(), true);

        $this->assertSame([], $result['accepted']);
        $this->assertCount(2, $result['discarded']);
    }

    public function test_one_bad_recommendation_does_not_take_the_good_ones_down(): void
    {
        $bad = $this->recommendation();
        $bad['evidence'] = [];

        $result = (new RecommendationValidator)->filter([$bad, $this->recommendation()], $this->findings());

        $this->assertCount(1, $result['accepted']);
        $this->assertCount(1, $result['discarded']);
    }
}
