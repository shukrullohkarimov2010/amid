<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Verification;

use App\DTO\ToolCall;
use App\Services\Verification\AnswerExtractor;
use App\Services\Verification\NumericProvenanceChecker;
use Tests\TestCase;

/**
 * Проверка происхождения чисел ловит самый опасный вид галлюцинации:
 * не пропущенную цифру, а появившуюся из ниоткуда.
 *
 * Половина тестов посвящена ложным срабатываниям — проверка, которая
 * блокирует правильные ответы, будет отключена, и защиты не станет вовсе.
 */
class NumericProvenanceCheckerTest extends TestCase
{
    private NumericProvenanceChecker $checker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->checker = new NumericProvenanceChecker(new AnswerExtractor);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<int, ToolCall>
     */
    private function toolCalls(array $result, array $arguments = []): array
    {
        return [new ToolCall('call_1', 'run_pivot_query', $arguments, $result)];
    }

    public function test_retail_weight_to_the_gram_is_checked_as_a_decimal(): void
    {
        $calls = $this->toolCalls(['weight' => 142.156, 'sold' => 0.062]);
        $this->assertSame([], $this->checker->findUnsourced('Было 142,156 кг, продано 0,062 кг.', $calls));
        $this->assertSame(['142,156'], $this->checker->findUnsourced('Остаток 142,156 кг', $this->toolCalls(['weight' => 312.5])));
    }

    /**
     * Живой случай: «какие товары закончились или закончатся» — остатки весовых товаров
     * стоят в таблице без «кг» рядом, и «118,782» читалось как сто восемнадцать тысяч.
     * Ответ целиком уходил в «Верификация данных не пройдена».
     */
    public function test_a_three_decimal_weight_in_a_russian_table_is_not_taken_for_thousands(): void
    {
        $calls = $this->toolCalls(['rows' => [['name' => 'Мука', 'stock' => '118.782'], ['name' => 'Сахар', 'stock' => '353.834']]]);

        $this->assertSame([], $this->checker->findUnsourced("| Товар | Остаток |\n|---|---|\n| Мука | 118,782 |\n| Сахар | 353,834 |", $calls));
        $this->assertSame([], $this->checker->findUnsourced('Мука: остаток 118,782, закончится раньше сахара.', $calls));
        // Выдуманный вес по-прежнему ловится.
        $this->assertSame(['219,005'], $this->checker->findUnsourced('Мука: остаток 219,005.', $calls));
        // В английском тексте запятая разделяет разряды.
        $this->assertSame(['118,782'], $this->checker->findUnsourced('Flour stock: 118,782.', $calls));
    }

    public function test_it_flags_a_number_that_never_appeared_in_the_data(): void
    {
        $toolCalls = $this->toolCalls([
            'success' => true,
            'data' => ['rows' => [['category' => 'Химия', 'revenue' => 1500000.0]]],
        ]);

        $response = 'Выручка по категории Химия составила 1 500 000 ₽, '
            .'а рентабельность — 27,5%.';

        // Рентабельности в данных не было — модель её придумала.
        $this->assertSame(['27,5'], $this->checker->findUnsourced($response, $toolCalls));
    }

    public function test_a_spoken_rate_per_thousand_supplies_the_denominator(): void
    {
        $arguments = ['values' => ['scale' => 1000]];
        $this->assertSame([], $this->checker->findUngroundedArguments($arguments, [], 'Сколько с каждой тысячи продаж?'));
        $this->assertSame(['1000'], $this->checker->findUngroundedArguments($arguments, [], 'Сколько продаж?'));
    }

    /**
     * «25 млн» — это не число 25, и совпадение с двадцатью пятью в данных
     * его не подтверждает.
     *
     * Живой случай: на вопрос об остатках модель дописала «продано товаров
     * с выручкой более 25 млн рублей» при настоящей выручке категории
     * в 21,6 млн. Ответ прошёл проверку, потому что цифра 25 нашлась
     * в результате инструмента — там лежало items_shown = 25.
     */
    public function test_a_magnitude_word_changes_the_value_being_checked(): void
    {
        $toolCalls = $this->toolCalls([
            'success' => true,
            'data' => [
                'totals' => ['stock_value' => 18667212.16],
                'items_shown' => 25,
            ],
        ]);

        $response = 'Запас 18 667 212,16 ₽, продано более чем на 25 млн рублей.';

        $this->assertSame(['25'], $this->checker->findUnsourced($response, $toolCalls));
    }

    /**
     * Обратное направление обязано продолжать работать: пересказ настоящего
     * числа в миллионах выдумкой не является.
     */
    public function test_a_real_number_retold_in_millions_is_still_sourced(): void
    {
        $toolCalls = $this->toolCalls([
            'success' => true,
            'data' => ['totals' => ['stock_value' => 18667212.16]],
        ]);

        $this->assertSame([], $this->checker->findUnsourced('Запас — 18,67 млн ₽.', $toolCalls));
    }

    public function test_it_accepts_numbers_taken_from_the_data(): void
    {
        $toolCalls = $this->toolCalls([
            'success' => true,
            'data' => [
                'rows' => [
                    ['category' => 'Химия', 'revenue' => 1500000.0, 'share_percent' => 62.5],
                    ['category' => 'Бумага', 'revenue' => 900000.0, 'share_percent' => 37.5],
                ],
                'totals' => ['revenue' => 2400000.0],
            ],
        ]);

        $response = 'Выручка: Химия — 1 500 000 ₽ (62,5%), Бумага — 900 000 ₽ (37,5%). '
            .'Итого 2 400 000 ₽.';

        $this->assertSame([], $this->checker->findUnsourced($response, $toolCalls));
    }

    /**
     * Модель вправе пересказать крупную сумму в миллионах — это то же число.
     */
    /**
     * Отрицательная величина из данных обязана быть воспроизводимой.
     *
     * Из ответа числа извлекаются без знака: «(-89 532,45)» становится
     * 89 532,45, а в данных та же величина лежит отрицательной. Пока
     * допустимые значения хранились только со знаком, сравнение не сходилось,
     * и любой ответ о снижении блокировался целиком — то есть вопрос «почему
     * упала выручка» не мог быть отвечен в принципе.
     */
    public function test_it_accepts_a_decline_written_without_its_sign(): void
    {
        $toolCalls = $this->toolCalls([
            'success' => true,
            'data' => ['top_decline_drivers' => [
                ['item' => 'Кофе в зёрнах «Чайный Путь»', 'change_absolute' => -89532.45],
            ]],
        ]);

        $response = 'Сильнее всего просело кофе в зёрнах «Чайный Путь» (-89532.45).';

        $this->assertSame([], $this->checker->findUnsourced($response, $toolCalls));
    }

    public function test_it_accepts_rescaled_retellings_of_large_numbers(): void
    {
        $toolCalls = $this->toolCalls([
            'data' => ['totals' => ['revenue' => 1234567.89]],
        ]);

        $response = 'Выручка составила около 1,23 млн ₽.';

        $this->assertSame([], $this->checker->findUnsourced($response, $toolCalls));
    }

    public function test_it_ignores_dates_and_years(): void
    {
        $toolCalls = $this->toolCalls(['data' => ['totals' => ['revenue' => 500000.0]]]);

        $response = 'По состоянию на 04.08.2026 выручка за 2026 год составила 500 000 ₽. '
            .'Данные обновлены 2026-08-04 в 03:15.';

        $this->assertSame([], $this->checker->findUnsourced($response, $toolCalls));
    }

    public function test_it_ignores_structural_numbering_and_top_n(): void
    {
        $toolCalls = $this->toolCalls([
            'data' => ['rows' => [['product_name' => 'Шампунь', 'revenue' => 250000.0]]],
        ], ['limit' => 10]);

        $response = "Топ-10 товаров:\n1. Шампунь — 250 000 ₽\n2. Мыло — данных нет";

        $this->assertSame([], $this->checker->findUnsourced($response, $toolCalls));
    }

    /**
     * Сноска о происхождении данных пишется приложением и называет адреса:
     * «mysql://127.0.0.1:3300/…», «http://192.168.137.1:8314/…». Октеты
     * адреса — не показатели, и проверка, принявшая «127.0» за выдуманное
     * число, объявляла верный ответ выдумкой: пользователь видел красную
     * ошибку под правильной цифрой.
     */
    public function test_it_ignores_addresses_named_in_the_origin_note(): void
    {
        $toolCalls = $this->toolCalls([
            'data' => ['rows' => [['revenue' => 45381100.85]]],
        ]);

        $response = "Выручка составила 45 381 100,85 ₽.\n\n*Источник:* эти числа выгружены из 1С "
            .'по адресу mysql://127.0.0.1:3300/one_c_probe (выгрузка от 2026-09-29 07:43:33), '
            .'а сейчас подключена другая база — http://192.168.137.1:8314/storeai/odata и 10.0.0.5:8080.';

        $this->assertSame([], $this->checker->findUnsourced($response, $toolCalls));
    }

    public function test_a_decimal_number_is_not_taken_for_an_address(): void
    {
        $toolCalls = $this->toolCalls([
            'data' => ['rows' => [['revenue' => 45381100.85]]],
        ]);

        // Рентабельности в данных нет, и «127,5» — дробное число, а не адрес.
        $this->assertSame(['127,5'], $this->checker->findUnsourced('Рентабельность составила 127,5 %.', $toolCalls));
    }

    public function test_it_accepts_numbers_that_came_from_the_user_question(): void
    {
        $toolCalls = $this->toolCalls(['data' => ['rows' => []]]);

        $response = 'За последние 180 дней продаж по этому артикулу не было.';

        $this->assertSame(
            [],
            $this->checker->findUnsourced($response, $toolCalls, 'что продавалось за 180 дней?'),
        );
    }

    /**
     * Числа внутри названий — часть данных, а не выдумка.
     */
    public function test_it_accepts_numbers_embedded_in_product_names(): void
    {
        $toolCalls = $this->toolCalls([
            'data' => ['rows' => [['product_name' => 'Шампунь Head & Shoulders 400 мл', 'quantity' => 253.0]]],
        ]);

        $response = 'Шампунь Head & Shoulders 400 мл — остаток 253 шт.';

        $this->assertSame([], $this->checker->findUnsourced($response, $toolCalls));
    }

    public function test_it_does_not_check_anything_when_tools_returned_no_numbers(): void
    {
        $toolCalls = $this->toolCalls(['data' => ['rows' => []], 'message' => 'нет данных']);

        $response = 'Данных нет.';

        $this->assertSame([], $this->checker->findUnsourced($response, $toolCalls));
    }

    /**
     * Ключевой сценарий: инструмент вернул один показатель, а модель
     * дополнила ответ вторым, «выведенным» самостоятельно.
     */
    public function test_it_flags_a_percentage_the_model_computed_on_its_own(): void
    {
        $toolCalls = $this->toolCalls([
            'data' => ['totals' => ['revenue' => 800000.0, 'baseline' => 1000000.0]],
        ]);

        $response = 'Выручка снизилась с 1 000 000 ₽ до 800 000 ₽, то есть на 20%.';

        // 20% инструмент не возвращал — расчёт сделала модель, и проверить
        // его нечем. Такие проценты обязан считать инструмент.
        $this->assertSame(['20'], $this->checker->findUnsourced($response, $toolCalls));
    }

    /**
     * Артикул — не число.
     *
     * Проверка вытаскивала 00699 из кода ALCO-00699 и объявляла верно
     * названный товар выдумкой: ответ пропадал целиком, а пользователь
     * видел «У меня нет данных по этому запросу» при полностью доступных
     * данных. Тире перебираются по классу \p{Pd}, потому что модель пишет
     * то ASCII-минус, то типографский, и перечень символов уже подводил.
     *
     * @dataProvider articleCodeDashes
     */
    public function test_an_article_code_is_never_taken_for_a_number(string $dash): void
    {
        $toolCalls = $this->toolCalls([
            'data' => ['rows' => [['sku' => 'ALCO'.$dash.'00699', 'price' => 10368.57]]],
        ]);

        $response = 'Самый дорогой товар — виски (артикул ALCO'.$dash.'00699), цена 10368.57.';

        $this->assertSame([], $this->checker->findUnsourced($response, $toolCalls));
    }

    /** @return array<string, array{string}> */
    public static function articleCodeDashes(): array
    {
        return [
            'ascii hyphen' => ['-'],
            'non-breaking hyphen' => ["\u{2011}"],
            'en dash' => ["\u{2013}"],
            'em dash' => ["\u{2014}"],
        ];
    }

    /**
     * Число не должно разваливаться на куски.
     *
     * Проверка происхождения держала собственную копию шаблона, и та
     * разбирала 10368.57 как 103 и 57 — сравнивались обрубки, а не числа.
     */
    public function test_a_decimal_is_matched_whole_against_the_tool_result(): void
    {
        $toolCalls = $this->toolCalls(['data' => ['rows' => [['price' => 10368.57]]]]);

        $this->assertSame([], $this->checker->findUnsourced('Цена 10368.57.', $toolCalls));

        // Копеечное расхождение на десяти тысячах укладывается в допуск
        // округления — это задумано, поэтому берётся заведомо чужое число.
        $this->assertSame(['20450.11'], $this->checker->findUnsourced('Цена 20450.11.', $toolCalls));
    }
}
