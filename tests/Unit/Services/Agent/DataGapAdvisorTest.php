<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\DataGapAdvisor;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Вопрос, которого учётные данные не покрывают, получает честный ответ.
 *
 * Проверяется главным образом граница: пробел обязан узнаваться там, где
 * данных действительно нет, и НЕ узнаваться там, где они есть. Слишком
 * широкий признак хуже отсутствия признака — он перехватит отвечаемый
 * вопрос и вместо ответа выдаст рассказ о нехватке данных.
 */
class DataGapAdvisorTest extends TestCase
{
    private DataGapAdvisor $advisor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->advisor = new DataGapAdvisor;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function questionsWithoutData(): array
    {
        return [
            'ушли без покупки' => ['почему покупатели уходят без покупки'],
            'конверсия' => ['какая у нас конверсия'],
            'посетители' => ['сколько посетителей заходит в магазин'],
            'конкуренты' => ['чем мы лучше конкурентов'],
            'доля рынка' => ['какая у нас доля рынка'],
            'брендинг' => ['как выстроить брендинг магазина'],
            'отзывы' => ['что делать с негативными отзывами'],
            'тренды' => ['какие новые технологии внедрить'],
            'часы' => ['какой у нас час пик'],
            'кассиры' => ['как работают кассиры по сменам'],
            'надёжность поставщиков' => ['сравни поставщиков по надёжности'],
            'долг перед поставщиками' => ['сколько мы должны поставщикам на сегодня'],
            'отсрочка поставщика' => ['какая отсрочка платежа у поставщика Азизи'],
            'сроки поставки' => ['кто из поставщиков задерживает поставки'],
        ];
    }

    #[DataProvider('questionsWithoutData')]
    public function test_a_question_without_data_is_recognised(string $question): void
    {
        $gap = $this->advisor->find($question);

        $this->assertNotNull($gap, "Пробел в данных не распознан: «{$question}».");

        $answer = $this->advisor->answer($gap);

        // Ответ обязан называть три вещи: чего нет, что завести, что откроется.
        $this->assertStringContainsString('нужно завести', $answer);
        $this->assertStringContainsString('Тогда откроется', $answer);
        $this->assertStringContainsString('не буду отвечать общими соображениями', $answer);
    }

    /**
     * Вопросы, на которые данные отвечают. Ни один не должен быть перехвачен.
     *
     * «Какие бренды продаются лучше» — про товары: названия брендов лежат
     * в наименованиях. Перехватить его признаком «бренд» значило бы отказать
     * там, где ответ есть.
     *
     * @return array<string, array{string}>
     */
    public static function questionsWithData(): array
    {
        return [
            'бренды' => ['какие бренды продаются лучше'],
            'смена ассортимента' => ['нужна ли смена ассортимента'],
            'средний чек' => ['как поднять средний чек'],
            'ассортимент' => ['что вывести из ассортимента'],
            'выручка' => ['какая была выручка за прошлый месяц'],
            'клиенты' => ['какие клиенты перестали заказывать'],
            'остатки' => ['сколько молока на складе'],
            'день недели' => ['в какой день недели больше продаж'],
            'артикул поставщика' => ['найди товар по артикулу поставщика 4600'],
            'штрихкод поставщика' => ['покажи штрихкод поставщика для молока'],
            'договор с поставщиком' => ['какой договор с поставщиком действует'],
            'возврат поставщику' => ['как оформить возврат товара поставщику'],
            // Поставщики, закупки и возвраты загружены в витрину: вопросы о них отвечаются данными, а не отказом.
            'поставщики, топ' => ['топ 10 крупных поставшиков'],
            'поставщик по имени' => ['Turkuaz Trade ,таджера поставшики'],
            'сколько поставщиков' => ['сколько поставщиков'],
            'товары поставщика' => ['какие товары привозит поставщик Колгейт'],
            'возвраты' => ['сколько было возвратов'],
            // Надёжность и отсрочка без поставщика в вопросе — не про поставщиков, и отказ про них здесь был бы неверен.
            'надёжность партнёров' => ['сравни партнёров по надёжности'],
            'надёжность оборудования' => ['насколько надёжна касса самообслуживания'],
            'отсрочка клиента' => ['какая отсрочка у розничного покупателя'],
        ];
    }

    #[DataProvider('questionsWithData')]
    public function test_an_answerable_question_is_not_intercepted(string $question): void
    {
        $this->assertNull(
            $this->advisor->find($question),
            "Отвечаемый вопрос перехвачен как пробел в данных: «{$question}».",
        );
    }

    /**
     * В ответе о пробеле нет ни одной цифры и ни одного совета по существу.
     *
     * Это и есть его смысл: он говорит про устройство данных, а не про то,
     * как вести торговлю. Появись здесь совет — его нечем было бы проверить,
     * и он ничем не отличался бы от выдумки.
     */
    public function test_the_answer_contains_no_figures_and_no_advice(): void
    {
        foreach (self::questionsWithoutData() as [$question]) {
            $answer = $this->advisor->answer((array) $this->advisor->find($question));

            $this->assertDoesNotMatchRegularExpression(
                '/\d+[\s.,]?\d*\s?(%|₽|руб|рубл)/u',
                $answer,
                "В ответе о нехватке данных появилась величина: «{$question}».",
            );
        }
    }

    /**
     * Отказ про поставщиков держится на отсутствии колонки в схеме и снимается сам,
     * когда загрузчик её добавит: правка списка пробелов не нужна. Колонка добавлена — отказ снят.
     */
    public function test_the_supplier_gap_follows_the_schema(): void
    {
        $method = new \ReflectionMethod(DataGapAdvisor::class, 'schemaHasAnyColumn');

        $this->assertTrue($method->invoke($this->advisor, ['supplier', 'supplier_name', 'vendor', 'contractor']));
        $this->assertTrue($method->invoke($this->advisor, ['supplier', 'sku']));
        $this->assertFalse($method->invoke($this->advisor, []));
    }

    public function test_the_supplier_answer_says_what_exists_and_what_is_missing(): void
    {
        $answer = $this->advisor->answer((array) $this->advisor->find('сравни поставщиков по надёжности'));

        $this->assertStringContainsString('Поставщики в витрине есть', $answer);
        $this->assertStringContainsString('остатка долга на дату', $answer);
    }
}
