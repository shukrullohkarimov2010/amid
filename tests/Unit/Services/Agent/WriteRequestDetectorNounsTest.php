<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\WriteRequestDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * «Изменение» как предмет анализа — не просьба изменить данные.
 *
 * «Что повлияло на изменение выручки в июле» получало отказ «я работаю
 * только в режиме чтения»: слово «изменение» плюс слово «выручка» составляло
 * пару «действие + предмет учёта». Возвратные формы прошедшего времени
 * («изменилась») правило уже отличало, отглагольное существительное — нет.
 */
class WriteRequestDetectorNounsTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function analyticalQuestions(): array
    {
        return [
            'на изменение' => ['что повлияло на изменение выручки в июле 2026 к июню'],
            'причины изменения' => ['какие причины изменения продаж'],
            'изменение цены как предмет' => ['как изменение цены повлияло на выручку'],
            'величина изменения' => ['какое было изменение маржи за квартал'],
            'динамика изменений' => ['покажи динамику изменения выручки по месяцам'],
            'за счёт изменения' => ['за счёт изменения среднего чека выросла выручка'],
        ];
    }

    #[DataProvider('analyticalQuestions')]
    public function test_a_noun_about_a_change_is_not_a_request_to_write(string $question): void
    {
        $this->assertFalse((new WriteRequestDetector)->isWriteRequest($question), $question);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function realRequests(): array
    {
        return [
            'внеси изменения' => ['внеси изменения в цену товара MILK-00011'],
            'сделай изменение' => ['сделай изменение цены на молоко'],
            'приказ' => ['измени выручку за июль'],
            'поменяй цену' => ['поменяй цену на сыр'],
            'удали' => ['удали все продажи за июль'],
            'проведи изменение' => ['проведи изменение остатков на складе'],
        ];
    }

    #[DataProvider('realRequests')]
    public function test_a_real_request_to_write_is_still_refused(string $question): void
    {
        $this->assertTrue((new WriteRequestDetector)->isWriteRequest($question), $question);
    }
}
