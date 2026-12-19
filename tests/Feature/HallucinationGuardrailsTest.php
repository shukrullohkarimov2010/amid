<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\ToolCall;
use App\Services\Agent\AgentService;
use App\Services\Verification\DataVerificationLayer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Регрессии по защите от выдуманных цифр.
 *
 * Проверяется рубеж, работающий на стриминговом пути — основном
 * в продакшене. Прежняя проверка опиралась на список имён инструментов
 * и потому молча выключалась для каждого нового инструмента.
 */
class HallucinationGuardrailsTest extends TestCase
{
    // Заблокированные ответы пишутся в журнал инцидентов — нужна схема БД.
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $result
     * @return array<int, ToolCall>
     */
    private function toolCall(string $name, array $result): array
    {
        return [new ToolCall('call_1', $name, [], $result)];
    }

    /**
     * @return array<string, mixed>
     */
    private function salesResult(): array
    {
        return [
            'success' => true,
            'data' => [
                'rows' => [['category' => 'Химия', 'revenue' => 1000000.0]],
                'totals' => ['revenue' => 1000000.0],
            ],
        ];
    }

    /**
     * Ключевая регрессия: защита не должна зависеть от того, вспомнил ли
     * разработчик дописать имя нового инструмента в список.
     *
     * @return array<string, array{string}>
     */
    public static function analyticsTools(): array
    {
        return [
            'run_pivot_query' => ['run_pivot_query'],
            'analyze_trend' => ['analyze_trend'],
            'abc_xyz_analysis' => ['abc_xyz_analysis'],
            'inventory_analytics' => ['inventory_analytics'],
            'order_analytics' => ['order_analytics'],
            'explain_change' => ['explain_change'],
            'detect_anomalies' => ['detect_anomalies'],
            // Инструмент, которого ещё нет: проверка обязана покрывать и его.
            'инструмент из будущего' => ['some_future_tool'],
        ];
    }

    #[DataProvider('analyticsTools')]
    public function test_invented_numbers_are_blocked_for_every_tool(string $tool): void
    {
        $layer = app(DataVerificationLayer::class);

        // Инструмент вернул 1 000 000, модель заявляет 7 500 000 и 42%.
        $verification = $layer->verify(
            'Выручка по категории Химия составила 7 500 000 ₽, рентабельность 42%.',
            $this->toolCall($tool, $this->salesResult()),
        );

        $this->assertFalse(
            $verification->passed,
            "Выдуманные цифры прошли проверку для инструмента {$tool}.",
        );
    }

    public function test_a_faithful_answer_still_passes(): void
    {
        $layer = app(DataVerificationLayer::class);

        $verification = $layer->verify(
            'По данным витрины выручка по категории Химия составила 1 000 000 ₽.',
            $this->toolCall('run_pivot_query', $this->salesResult()),
        );

        $this->assertTrue(
            $verification->passed,
            'Корректный ответ заблокирован — проверка даёт ложные срабатывания.',
        );
    }

    /**
     * Отсутствие данных — достоверный ответ, а не повод для блокировки.
     */
    public function test_an_honest_no_data_answer_passes(): void
    {
        $layer = app(DataVerificationLayer::class);

        $verification = $layer->verify(
            'По запросу данные не найдены.',
            $this->toolCall('run_pivot_query', [
                'success' => true,
                'data' => ['rows' => [], 'row_count' => 0],
            ]),
        );

        $this->assertTrue($verification->passed);
    }

    /**
     * Отказ в стриминге обязан приходить отдельным событием, по которому
     * клиент снимает сообщение. Дописывание «у меня нет данных» к уже
     * показанным выдуманным цифрам оставляло бы оба утверждения на экране.
     */
    public function test_stream_rejection_is_detected_as_a_replacement_not_an_append(): void
    {
        $agent = app(AgentService::class);

        $method = new \ReflectionMethod($agent, 'isRejection');

        $original = 'Выручка составила 7 500 000 ₽.';

        // Замена ответа целиком — отказ.
        $this->assertTrue($method->invoke($agent, 'У меня нет данных по этому запросу.', $original));

        // Дописанная сноска об источниках — не отказ.
        $this->assertFalse($method->invoke(
            $agent,
            $original."\n\n---\n*Источники данных:* 10.08.2026 (данные 1С)",
            $original,
        ));

        // Пустой исходный ответ: сообщение проверки и есть ответ.
        $this->assertFalse($method->invoke($agent, 'У меня нет данных по этому запросу.', ''));
    }

    /**
     * Вопрос о причинах и предпочтениях обязан считаться запросом к данным.
     *
     * Это самая тихая из дыр: ответ на «на что покупатели обращают внимание»
     * не содержит ни одной цифры, поэтому числовые проверки его пропускают
     * целиком. Единственное, что стоит между таким вопросом и рассказом
     * модели о рынке вообще, — принуждение к вызову инструмента.
     *
     * @param  string  $question  вопрос, который обязан требовать инструмента
     */
    #[DataProvider('reasoningQuestions')]
    public function test_questions_about_causes_require_a_tool(string $question): void
    {
        $agent = app(AgentService::class);

        $method = new \ReflectionMethod($agent, 'isDataQuery');

        $this->assertTrue(
            $method->invoke($agent, $question),
            "Вопрос «{$question}» не потребовал инструмента — модель ответит по памяти.",
        );
    }

    /**
     * Оговорку о природе данных ставит приложение, а не модель.
     *
     * Ответ о предпочтениях покупателя проходит числовые рубежи целиком:
     * проверять в нём нечего, все цифры взяты из витрины. Единственное, что
     * отделяет «объём объясняет 38% разброса выручки» от «покупатель
     * смотрит на объём», — сказанная вслух граница применимости, и она не
     * может зависеть от того, вспомнила ли модель правило промпта.
     */
    public function test_a_behavioural_answer_carries_the_caveat_appended_by_the_application(): void
    {
        $agent = app(AgentService::class);
        $method = new \ReflectionMethod($agent, 'withBehaviourCaveat');

        $answer = 'Объём объясняет 38% различий выручки между товарами, вкус — 4%.';

        $withCaveat = $method->invoke($agent, $answer, $this->toolCall('analyze_product_attributes', [
            'success' => true,
            'data' => ['ranking' => [['attribute' => 'volume', 'explains_percent' => 38.0]]],
        ]));

        $this->assertStringStartsWith($answer, $withCaveat);
        $this->assertStringContainsString('не наблюдение за покупателем', $withCaveat);
        $this->assertStringContainsString('не доказывает причину', $withCaveat);
    }

    /**
     * Ответ о показателе оговорки не получает: там она была бы шумом.
     */
    public function test_an_ordinary_answer_is_left_alone(): void
    {
        $agent = app(AgentService::class);
        $method = new \ReflectionMethod($agent, 'withBehaviourCaveat');

        $answer = 'Выручка за июль составила 1 000 000 ₽.';

        $this->assertSame(
            $answer,
            $method->invoke($agent, $answer, $this->toolCall('run_pivot_query', $this->salesResult())),
        );
    }

    /**
     * Модель видит оговорку в истории диалога и воспроизводит её — ровно
     * то, что уже случилось с подписью источника. Приписок обязана остаться
     * одна.
     */
    public function test_the_caveat_written_by_the_model_is_replaced_not_duplicated(): void
    {
        $agent = app(AgentService::class);
        $method = new \ReflectionMethod($agent, 'withBehaviourCaveat');

        $answer = "Вместе с лимонадом чаще всего берут чипсы.\n\n"
            .'*Оговорка:* это структура фактических продаж, а не наблюдение за покупателем.';

        $result = $method->invoke($agent, $answer, $this->toolCall('basket_analysis', [
            'success' => true,
            'data' => ['pairs' => [['product' => 'Чипсы', 'lift' => 2.4]]],
        ]));

        $this->assertSame(1, substr_count($result, 'Оговорка:'));
        $this->assertStringStartsWith('Вместе с лимонадом чаще всего берут чипсы.', $result);
    }

    /**
     * Подменённый период называется датами, а не словом из вопроса.
     *
     * Витрина отстаёт от календаря, и окно «вчера» сдвигается к последней
     * выгруженной дате. Живой прогон: агент ответил «Вчера выручка составила
     * 3 394 141,03 RUB» — это выручка 13 августа, а «вчера» было 26-м.
     * Число настоящее, поэтому числовые рубежи такой ответ пропускают:
     * подменено не число, а день, к которому оно относится.
     */
    public function test_a_shifted_period_is_named_by_its_dates(): void
    {
        $agent = app(AgentService::class);
        $method = new \ReflectionMethod($agent, 'withPeriodNote');

        $answer = 'Вчера выручка составила 3 394 141,03 RUB.';

        $result = $method->invoke($agent, $answer, $this->toolCall('run_pivot_query', [
            'success' => true,
            'data' => [
                'rows' => [['revenue' => 3394141.03]],
                'period' => [
                    'start' => '2026-08-13',
                    'end' => '2026-08-13',
                    'label' => 'вчера по загруженным данным (по 2026-08-13)',
                    'days' => 1,
                    'shifted' => true,
                    'requested_label' => 'вчера',
                    // Сдвиг в тринадцать дней — существенный: столько
                    // отстаёт витрина на тестовом наборе.
                    'shift_days' => 13,
                ],
            ],
        ]));

        // Что запрошено и что показано, говорится первой строкой, а не припиской внизу.
        $this->assertStringEndsWith($answer, $result);
        $this->assertStringStartsWith('*Запрошено:* вчера', $result);
        $this->assertStringContainsString('13 августа 2026', $result);
        $this->assertStringContainsString('вчера', $result);
    }

    /**
     * Обычный период приписки не получает: она была бы шумом в каждом ответе.
     */
    public function test_an_ordinary_period_gets_no_note(): void
    {
        $agent = app(AgentService::class);
        $method = new \ReflectionMethod($agent, 'withPeriodNote');

        $answer = 'Выручка за июль составила 108 552 644,56 ₽.';

        $this->assertSame($answer, $method->invoke($agent, $answer, $this->toolCall('run_pivot_query', [
            'success' => true,
            'data' => [
                'rows' => [['revenue' => 108552644.56]],
                'period' => [
                    'start' => '2026-07-01',
                    'end' => '2026-07-31',
                    'label' => 'прошлый месяц',
                    'days' => 31,
                    'shifted' => false,
                    'shift_days' => 0,
                ],
            ],
        ])));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function reasoningQuestions(): array
    {
        return [
            'на что смотрит покупатель' => [
                'на что покупатели напитков прежде чем купить какой то лимонад обращают '
                .'внимание на вкус или мл и какие это напитки сделай анализ',
            ],
            'что важнее' => ['что важнее для продаж — упаковка или бренд'],
            'почему продаётся' => ['почему одни лимонады продаются лучше других'],
            'анализ ассортимента' => ['проанализируй ассортимент напитков'],
            'предпочтения' => ['какие предпочтения у покупателей в категории соков'],
        ];
    }

    /**
     * Прогон 268 вопросов: «остатки на (stock_balance_date — 2026-09-28)». Прежнее правило снимало только
     * имя, стоящее в скобках одно; имя перед значением оставалось. Значение не трогается, и подпись
     * источника вида «базы one_c_supermarkets» тоже.
     */
    public function test_a_field_name_before_its_value_is_removed_but_the_value_stays(): void
    {
        $agent = app(AgentService::class);
        $method = new \ReflectionMethod($agent, 'stripFieldNames');

        $this->assertSame(
            'Остатки обновлены 01 октября (2026-09-28).',
            $method->invoke($agent, 'Остатки обновлены 01 октября (stock_balance_date — 2026-09-28).'),
        );
        $this->assertSame('Позиций под риском: 5.', $method->invoke($agent, 'Позиций под риском: stockout_risk_positions: 5.'));
        $this->assertSame(
            'Данные загружены из базы one_c_supermarkets, остатки на 28 сентября.',
            $method->invoke($agent, 'Данные загружены из базы one_c_supermarkets, остатки на 28 сентября.'),
        );
    }

    /**
     * Прогон 120 вопросов: облачная модель написала «567 530 026,8900025» — хвост двоичной дроби из результата
     * инструмента. Лишние знаки отбрасываются до того, как результат увидит модель; малые доли не трогаются.
     */
    public function test_binary_fraction_noise_is_trimmed_before_the_model_sees_a_result(): void
    {
        $agent = app(AgentService::class);
        $method = new \ReflectionMethod($agent, 'compactForModel');

        $compact = $method->invoke($agent, ['success' => true, 'data' => ['revenue' => 567530026.8900025, 'margin' => 147076313.93999997, 'share' => 0.0004, 'count' => 12]]);

        $this->assertSame(567530026.89, $compact['data']['revenue']);
        $this->assertSame(147076313.94, $compact['data']['margin']);
        $this->assertSame(0.0004, $compact['data']['share']);
        $this->assertSame(12, $compact['data']['count']);
    }

    /**
     * Шум в числе («544 701 121,8600037») доходил до пользователя через сборщик ответа, который читает результат
     * инструмента мимо сжатия. Округление стоит там, где результат появляется, — сразу после вызова инструмента.
     */
    public function test_float_noise_is_trimmed_where_the_result_is_born(): void
    {
        $agent = app(AgentService::class);
        $method = new \ReflectionMethod($agent, 'withoutFloatNoise');

        $clean = $method->invoke($agent, ['current' => ['revenue' => 544701121.8600037, 'rows' => [['margin' => 147076313.93999997, 'share' => 0.0004, 'count' => 12]]]]);

        $this->assertSame(544701121.86, $clean['current']['revenue']);
        $this->assertSame(147076313.94, $clean['current']['rows'][0]['margin']);
        $this->assertSame(0.0004, $clean['current']['rows'][0]['share']);
        $this->assertSame(12, $clean['current']['rows'][0]['count']);
    }

    /**
     * Прогон 120 вопросов: на «почему упали продажи в сентябре» локальная модель объяснила падение, которого не было
     * (выручка выросла на 4,19%). Направление изменения берётся из результата разбора, и расхождение с вопросом
     * называет приложение — теми же числами, что лежат в результате.
     */
    public function test_a_false_premise_about_the_direction_of_change_is_corrected_by_the_application(): void
    {
        $agent = app(AgentService::class);
        $method = new \ReflectionMethod($agent, 'withPremiseNote');

        $grew = $this->toolCall('explain_change', ['success' => true, 'data' => ['totals' => [
            'current' => 567530026.89, 'baseline' => 544701121.86, 'change_absolute' => 22828905.03, 'change_percent' => 4.19,
        ]]]);

        $corrected = $method->invoke($agent, 'Продажи упали из-за ликёра.', $grew, 'почему упали продажи в сентябре 2026');

        $this->assertStringContainsString('не снизился, а вырос', $corrected);
        $this->assertStringContainsString('567 530 026,89 против 544 701 121,86', $corrected);
        $this->assertStringContainsString('4,19%', $corrected);
        $this->assertStringNotContainsString('ликёр', $corrected, 'Объяснение несуществующего падения должно быть заменено.');

        // Модель сама поправила посылку — её текст остаётся.
        $own = 'Продажи не упали: выручка выросла за счёт объёма.';
        $this->assertSame($own, $method->invoke($agent, $own, $grew, 'почему упали продажи в сентябре 2026'));

        // Посылка верна — ответ не трогается.
        $this->assertSame('Выручка выросла.', $method->invoke($agent, 'Выручка выросла.', $grew, 'почему выросла выручка в сентябре 2026'));
        // Вопрос без утверждения о направлении — тоже.
        $this->assertSame('Ответ.', $method->invoke($agent, 'Ответ.', $grew, 'что повлияло на выручку в сентябре 2026'));

        $fell = $this->toolCall('explain_change', ['success' => true, 'data' => ['totals' => [
            'current' => 100.0, 'baseline' => 120.0, 'change_absolute' => -20.0, 'change_percent' => -16.67,
        ]]]);

        $this->assertStringContainsString('не вырос, а снизился', $method->invoke($agent, 'Рост из-за пива.', $fell, 'за счёт чего вырос оборот'));
    }

    /**
     * «Какие магазины продали больше 8 млн» — шесть строк в результате, а модель называет три и пишет «остальные на графике».
     * Короткий список целиком посчитан запросом, и недостающие строки дописывает приложение.
     */
    public function test_a_shortened_short_list_is_completed_from_the_result(): void
    {
        $agent = app(AgentService::class);
        $method = new \ReflectionMethod($agent, 'withCompleteList');

        $rows = [];

        foreach (['Магазин А' => 11991557.22, 'Магазин Б' => 10277259.07, 'Магазин В' => 9578750.36] as $name => $value) {
            $rows[] = ['warehouse' => $name, 'revenue' => $value];
        }

        $call = $this->toolCall('run_pivot_query', ['success' => true, 'data' => [
            'dimensions' => ['warehouse'], 'measures' => ['revenue' => ['label' => 'Выручка', 'unit' => '']],
            'rows' => $rows, 'rows_matching_threshold' => 3, 'rows_before_threshold' => 8,
        ]]);

        $short = $method->invoke($agent, 'Больше 8 млн продали три магазина, например «Магазин А» — 11 991 557,22.', $call);

        $this->assertStringContainsString('Полный перечень (3)', $short);
        $this->assertStringContainsString('• Магазин Б — 10 277 259,07', $short);
        $this->assertStringContainsString('• Магазин В — 9 578 750,36', $short);

        $full = 'Магазин А, Магазин Б и Магазин В продали больше 8 млн.';

        $this->assertSame($full, $method->invoke($agent, $full, $call), 'Полный ответ не дополняется.');
    }

    /**
     * «Какая категория просела сильнее всего в августе» спрашивает о части: при росте итога категория может упасть,
     * и честный ответ «Мясо и птица, −4,36 млн» заменялся шаблоном «по данным показатель не снизился, а вырос».
     */
    public function test_a_question_about_which_part_fell_is_not_corrected_by_the_total(): void
    {
        $agent = app(AgentService::class);
        $method = new \ReflectionMethod($agent, 'withPremiseNote');

        $grew = $this->toolCall('explain_change', ['success' => true, 'data' => ['totals' => [
            'current' => 607365360.67, 'baseline' => 585115903.27, 'change_absolute' => 22249457.4, 'change_percent' => 3.8,
        ]]]);

        $honest = 'Сильнее всего просела категория «Мясо и птица»: −4 359 374,92.';

        foreach (['какая категория сильнее всего просела в августе по сравнению с июлем', 'какие товары упали в августе', 'в каких магазинах упала выручка', 'какой магазин просел сильнее всех'] as $question) {
            $this->assertSame($honest, $method->invoke($agent, $honest, $grew, $question), $question);
        }
    }
}
