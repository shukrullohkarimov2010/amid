<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\TestCase;

/**
 * Вопрос о существующей категории из нескольких слов не отвергается, о несуществующей — отвергается.
 */
final class MultiWordCategoryRefusalTest extends TestCase
{
    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver(new FakeAssortment(categories: ['Гель для стирки жидкие', 'Гель для душа', 'Бакалея'])),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
        );
    }

    public function test_an_existing_multi_word_category_is_not_refused(): void
    {
        $this->assertNull($this->planner->missingEntity('маржа по категории Гель для стирки жидкие за 30 дней'));
    }

    public function test_a_category_that_does_not_exist_is_still_refused(): void
    {
        $this->assertNotNull($this->planner->missingEntity('маржа по категории Гель для мытья посуды за 30 дней'));
    }
}
