<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\AudienceProfiles;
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
 * Точка зрения меняет вопрос к данным, а не право на данные.
 *
 * Один и тот же вопрос «что сейчас лучше всего продаётся» управляющему
 * означает закрытый месяц по категориям и деньги, категорийному менеджеру —
 * квартал по позициям и штуки. Оба ответа верны, и различает их не тон,
 * а то, что посчитано.
 *
 * Главное, что здесь проверяется, — границы этого механизма: слово
 * пользователя сильнее умолчания, и ни одно право точкой зрения не выдаётся.
 */
class AudienceTest extends TestCase
{
    private QueryPlanner $planner;

    private AudienceProfiles $profiles;

    protected function setUp(): void
    {
        parent::setUp();

        $this->planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver(new FakeAssortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
        );
        $this->profiles = new AudienceProfiles;
    }

    public function test_without_a_perspective_nothing_changes(): void
    {
        $withNone = $this->planner->planAll('что сейчас лучше всего продается')[0];
        $withUnknown = $this->planner->planAll(
            'что сейчас лучше всего продается',
            $this->profiles->resolve('незнакомая-точка-зрения'),
        )[0];

        $this->assertSame($withNone->arguments, $withUnknown->arguments);
        $this->assertSame(['product_name'], $withNone->arguments['dimensions']);
        // «Лучше всего продаётся» — рейтинг по количеству проданных единиц, выручка рядом.
        $this->assertSame(['quantity', 'revenue'], $withNone->arguments['measures']);
    }

    /**
     * Управляющий мыслит магазином и закрытыми месяцами. «Последние 30 дней»
     * упираются в неполную неделю выгрузки и дают ложное падение.
     */
    public function test_the_director_gets_the_store_by_categories_and_money(): void
    {
        $plan = $this->planner->planAll(
            'что сейчас лучше всего продается',
            $this->profiles->byKey(AudienceProfiles::DIRECTOR),
        )[0];

        $this->assertSame(['category'], $plan->arguments['dimensions']);
        $this->assertSame(['quantity', 'revenue', 'margin'], $plan->arguments['measures']);
        $this->assertSame('last_month', $plan->arguments['period']);
        $this->assertStringContainsString('деньгами и долями', (string) $plan->focus);
    }

    /**
     * Категорийный менеджер работает позициями, и горизонт у него квартал.
     */
    public function test_the_category_manager_gets_positions_and_units(): void
    {
        $plan = $this->planner->planAll(
            'что сейчас лучше всего продается',
            $this->profiles->byKey(AudienceProfiles::CATEGORY_MANAGER),
        )[0];

        $this->assertSame(['product_name'], $plan->arguments['dimensions']);
        $this->assertSame(['quantity', 'revenue'], $plan->arguments['measures']);
        $this->assertSame('last_90_days', $plan->arguments['period']);
        $this->assertStringContainsString('позициями', (string) $plan->focus);
    }

    /**
     * Самая важная граница: умолчание заполняет пустоту, а не спорит
     * со спрошенным. Иначе «выручка за прошлую неделю» у управляющего молча
     * стала бы выручкой за месяц — ответ не о том, о чём спросили.
     */
    public function test_a_named_period_beats_the_perspective_default(): void
    {
        $plan = $this->planner->planAll(
            'выручка за прошлую неделю',
            $this->profiles->byKey(AudienceProfiles::DIRECTOR),
        )[0];

        $this->assertSame('last_week', $plan->arguments['period']);
    }

    /**
     * То же с разрезом: назван — берётся названный.
     */
    public function test_a_named_dimension_beats_the_perspective_default(): void
    {
        $plan = $this->planner->planAll(
            'топ 5 товаров по выручке',
            $this->profiles->byKey(AudienceProfiles::DIRECTOR),
        )[0];

        $this->assertSame(['product_name'], $plan->arguments['dimensions']);
    }

    /**
     * Точка зрения может быть названа прямо.
     */
    public function test_a_perspective_can_be_spoken_in_the_question(): void
    {
        $this->assertSame(
            'Категорийный менеджер',
            $this->profiles->resolve(null, 'как категорийный менеджер — сколько заработал магазин')->label,
        );

        $this->assertSame(
            'Управляющий магазином',
            $this->profiles->resolve(null, 'ответь как управляющий: что вывести из ассортимента')->label,
        );

        // Названная прямо сильнее распознанной по содержанию: в обоих
        // вопросах выше содержание говорит об обратной точке зрения.
        $this->assertSame(
            'Управляющий магазином',
            $this->profiles->resolve(AudienceProfiles::DIRECTOR, 'как категорийный менеджер, что вывести')->label,
        );
    }

    /**
     * Чат определяет точку зрения сам: спрашивать её отдельно значило бы
     * требовать выбрать роль прежде, чем задать вопрос.
     *
     * @return array<string, array{string, string}>
     */
    public static function questionsWithAnObviousPerspective(): array
    {
        return [
            'ассортимент' => ['что вывести из ассортимента', 'Категорийный менеджер'],
            'позиции' => ['какие товары самые ходовые', 'Категорийный менеджер'],
            'чеки' => ['с чем берут молоко', 'Категорийный менеджер'],
            'остатки' => ['сколько молока на складе', 'Категорийный менеджер'],
            'деньги' => ['как дела с продажами', 'Управляющий магазином'],
            'магазин' => ['что можно улучшить в магазине', 'Управляющий магазином'],
            'выручка' => ['почему упала выручка', 'Управляющий магазином'],
        ];
    }

    #[DataProvider('questionsWithAnObviousPerspective')]
    public function test_the_perspective_is_inferred_from_the_question(string $question, string $expected): void
    {
        $this->assertSame($expected, $this->profiles->resolve(null, $question)->label);
    }

    /**
     * Неузнанный вопрос точки зрения не получает.
     *
     * Это не неудача, а нормальный режим: ошибочно угаданная точка зрения
     * молча меняет период ответа, а вопрос без неё просто отвечается общими
     * умолчаниями — ровно так чат работал всегда.
     */
    public function test_an_unrecognised_question_gets_no_perspective(): void
    {
        foreach (['привет', 'что ты умеешь', 'что сейчас лучше всего продается'] as $question) {
            $this->assertFalse(
                $this->profiles->resolve(null, $question)->isKnown(),
                "Вопрос «{$question}» не должен был получить точку зрения.",
            );
        }
    }

    /**
     * Период, выбранный методом, умолчанием точки зрения не подменяется.
     *
     * У разбора ассортимента квартал — часть расчёта: по одному месяцу
     * стабильность спроса не оценивают, и месяц управляющего сломал бы
     * сам метод, а не только период ответа.
     */
    public function test_a_deliberate_period_survives_the_perspective(): void
    {
        $plan = $this->planner->planAll(
            'что можно улучшить в магазине',
            $this->profiles->byKey(AudienceProfiles::DIRECTOR),
        )[0];

        $this->assertSame('abc_xyz_analysis', $plan->tool);
        $this->assertSame('last_90_days', $plan->arguments['period']);
    }

    /**
     * Точка зрения не выдаёт прав и не открывает данных.
     *
     * Проверяется по существу: она умеет менять только аргументы вызова
     * и текст указания — ни имени инструмента, ни отбора по доступу
     * в ней нет вовсе.
     */
    public function test_a_perspective_never_widens_access(): void
    {
        $question = 'что сейчас лучше всего продается';
        $neutral = $this->planner->planAll($question)[0];

        foreach ([AudienceProfiles::DIRECTOR, AudienceProfiles::CATEGORY_MANAGER] as $key) {
            $plan = $this->planner->planAll($question, $this->profiles->byKey($key))[0];

            // Инструмент тот же: точка зрения не даёт доступа к другому.
            $this->assertSame($neutral->tool, $plan->tool);

            // И никаких прав в аргументах не появляется.
            $this->assertArrayNotHasKey('permission', $plan->arguments);
            $this->assertArrayNotHasKey('role', $plan->arguments);
        }
    }

    /**
     * Точки зрения заведены только там, где за ними стоят данные.
     *
     * «Старший смены» и «HR» отсутствуют намеренно: в продажах хранится
     * только дата — ни времени суток, ни кассира, ни смены, — а справочник
     * сотрудников 1С пуст. Точка зрения без данных даёт не ответы,
     * а правдоподобные управленческие соображения.
     */
    public function test_only_perspectives_backed_by_data_exist(): void
    {
        $this->assertSame(
            [AudienceProfiles::DIRECTOR, AudienceProfiles::CATEGORY_MANAGER],
            array_keys($this->profiles->available()),
        );

        foreach (['hr', 'shift-lead', 'старший-смены'] as $absent) {
            $this->assertFalse($this->profiles->byKey($absent)->isKnown());
        }
    }
}
