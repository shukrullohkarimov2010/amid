<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Verification;

use App\DTO\ToolCall;
use App\Services\Verification\TextProvenanceChecker;
use PHPUnit\Framework\TestCase;

/**
 * Происхождение названий в аргументах инструментов.
 *
 * У проверки две обязанности, и обе проверяются здесь. Она должна ловить
 * название, взявшееся ниоткуда: поиск «молоток» на вопрос об остатках
 * в Казани стоил пользователю ответа. И она не должна мешать нормальной
 * работе: «Химки» из аргумента и «Химках» из вопроса — одно слово, и
 * отклонённый по такому поводу вызов стоил бы ответа точно так же.
 */
class TextProvenanceCheckerTest extends TestCase
{
    private TextProvenanceChecker $checker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->checker = new TextProvenanceChecker;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<int, ToolCall>  $previous
     * @return array<string, string>
     */
    private function check(array $arguments, string $query, array $previous = []): array
    {
        return $this->checker->findUngrounded($arguments, array_keys($arguments), $query, $previous);
    }

    public function test_a_name_absent_from_the_conversation_is_reported(): void
    {
        $ungrounded = $this->check(['query' => 'молоток'], 'Сколько позиций в Казани и сколько закончилось?');

        $this->assertSame(['query' => 'молоток'], $ungrounded);
    }

    /**
     * Русское словоизменение не должно выглядеть выдумкой.
     */
    public function test_an_inflected_form_from_the_question_is_grounded(): void
    {
        $this->assertSame([], $this->check(['warehouse' => 'Химки'], 'Что заканчивается в Химках?'));
        $this->assertSame([], $this->check(['query' => 'шампунь'], 'какие шампуни есть в продаже'));
        $this->assertSame([], $this->check(['warehouse' => 'Казань'], 'сколько позиций в Казани'));
    }

    /**
     * Дополнение названия официальным продолжением допустимо: достаточно,
     * чтобы одно значимое слово было связано с разговором.
     */
    public function test_an_official_name_extending_the_question_is_grounded(): void
    {
        $this->assertSame([], $this->check(['category' => 'Напитки безалкогольные'], 'проанализируй напитки'));
    }

    /**
     * Значение из результата предыдущего вызова — законный источник:
     * так работает связка «уточнить справочник, затем посчитать».
     */
    public function test_a_value_from_a_previous_result_is_grounded(): void
    {
        $previous = [new ToolCall('c1', 'get_inventory', [], [
            'success' => true,
            'data' => ['departments' => [['name' => 'Свежие продукты'], ['name' => 'Бакалея и заморозка']]],
        ])];

        $this->assertSame([], $this->check(['department' => 'Свежие продукты'], 'какие отделы есть', $previous));
    }

    /**
     * Товар, не связанный с вопросом ни одним словом, отклоняется.
     *
     * Проверка намеренно терпима к близким формам («молоко» и «молоток»
     * сходятся четырьмя буквами и разницей в две — такой вызов пройдёт).
     * Это осознанный размен: ложный отказ лишает пользователя ответа
     * немедленно, а близкое по написанию название даст честное
     * «не найдено» на следующем шаге.
     */
    public function test_an_unrelated_product_is_reported(): void
    {
        $this->assertSame(
            ['query' => 'кефир'],
            $this->check(['query' => 'кефир'], 'сколько позиций в Казани'),
        );
    }

    /**
     * Артикул проверяется точным вхождением: значимых слов в нём нет.
     */
    public function test_a_sku_must_appear_verbatim(): void
    {
        $this->assertSame([], $this->check(['sku' => 'MILK-00013'], 'остатки по артикулу MILK-00013'));
        $this->assertSame(['sku' => 'MILK-99999'], $this->check(['sku' => 'MILK-99999'], 'остатки по артикулу MILK-00013'));
    }

    /**
     * Аргументы, не перечисленные инструментом, не проверяются: режим работы
     * и объём выдачи выбирает модель, и в вопросе их быть не может.
     */
    public function test_only_the_declared_fields_are_checked(): void
    {
        $ungrounded = $this->checker->findUngrounded(
            ['action' => 'stock_by_warehouse', 'warehouse' => 'Химки'],
            ['warehouse'],
            'что заканчивается в Химках',
            [],
        );

        $this->assertSame([], $ungrounded);
    }
}
