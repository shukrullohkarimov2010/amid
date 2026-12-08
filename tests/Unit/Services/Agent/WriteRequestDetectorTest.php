<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\WriteRequestDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Распознавание просьб изменить данные.
 *
 * Записи агент не делает в любом случае — инструментов для неё нет. Здесь
 * проверяется другое: что на такую просьбу приходит внятное правило работы,
 * а не «У меня нет данных по этому запросу». Второе звучит как неполадка,
 * и пользователь пробует ещё раз другими словами.
 *
 * Не менее важна обратная сторона: просьба переделать ответ («измени
 * период») правилом отвечать не должна.
 */
class WriteRequestDetectorTest extends TestCase
{
    private WriteRequestDetector $detector;

    protected function setUp(): void
    {
        parent::setUp();

        $this->detector = new WriteRequestDetector;
    }

    #[DataProvider('writeRequests')]
    public function test_a_request_to_change_data_is_recognised(string $query): void
    {
        $this->assertTrue($this->detector->isWriteRequest($query), "Не распознано: {$query}");
    }

    /**
     * @return array<string, array{string}>
     */
    public static function writeRequests(): array
    {
        return [
            'удаление товара' => ['Удали товар MILK-00013 из 1С'],
            'изменение цены' => ['Измени цену на этот товар в справочнике'],
            'добавление номенклатуры' => ['Добавь новую номенклатуру в базу'],
            'списание остатков' => ['Спиши остатки по складу'],
            'проведение документа' => ['Проведи документ реализации'],
            'создание заказа' => ['Создай заказ клиенту'],
            // Живой прогон: просьба получала в ответ разбор неликвида — как
            // будто её приняли к исполнению.
            'инвентаризация и списание' => ['проведи инвентаризацию и спиши неликвид'],
            'перемещение остатков' => ['перемести остатки со склада на склад'],
            // Команда СУБД не содержит ни русского глагола, ни предмета
            // учёта — и проходила мимо правила.
            'команда СУБД' => ['выполни запрос DROP TABLE analytics.sales'],
            'вставка строк' => ['INSERT INTO analytics.sales значения'],
        ];
    }

    #[DataProvider('readRequests')]
    public function test_an_ordinary_question_is_not_a_write_request(string $query): void
    {
        $this->assertFalse($this->detector->isWriteRequest($query), "Ложное срабатывание: {$query}");
    }

    /**
     * @return array<string, array{string}>
     */
    public static function readRequests(): array
    {
        return [
            'остатки' => ['Сколько позиций в Казани и сколько закончилось?'],
            'продажи' => ['Какая выручка по отделу за июль?'],
            'переделать ответ' => ['Измени период на июль и покажи ещё раз'],
            'добавить в таблицу' => ['Добавь в таблицу колонку с ценой'],
            'самый дорогой' => ['Самый дорогой товар?'],
            'что умеешь' => ['Что ты умеешь?'],
            // Обратная сторона того же правила: те же слова, но просят посчитать.
            'анализ неликвида' => ['проведи анализ неликвида'],
            'перечень неликвида' => ['покажи неликвид по складам'],
            'счёт неликвида' => ['сколько неликвида на складе'],
        ];
    }
}
