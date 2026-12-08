<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\AgentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Подпись источника ставит приложение, и ровно один раз.
 *
 * Модель видит подпись в истории диалога и начинает воспроизводить её сама —
 * пользователь получает ответ с двумя одинаковыми подписями подряд. Просить
 * модель так не делать недостаточно: правило в промпте она соблюдает не
 * всегда, поэтому хвост снимается на выходе.
 */
class SourceFooterTest extends TestCase
{
    use RefreshDatabase;

    private function strip(string $content): string
    {
        $method = new ReflectionMethod(AgentService::class, 'stripSourceFooter');

        return $method->invoke(app(AgentService::class), $content);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function footers(): array
    {
        return [
            'как ставит приложение' => ["\n\n---\n*Источник данных:* 1С"],
            'полужирным' => ["\n\n**Источник данных:** 1С"],
            'без разметки' => ["\n\nИсточник данных: 1С"],
            'короткая форма' => ["\n\n---\nИсточник: 1С"],
            'с точкой в конце' => ["\n\n*Источник данных:* 1С.\n"],
            'с названием базы' => ["\n\n---\n*Источник данных:* MySQL / MariaDB · one_c_supermarkets"],
            'с названием HTTP-сервиса' => ["\n\n---\n*Источник данных:* 1С · 192.168.137.1"],
        ];
    }

    #[DataProvider('footers')]
    public function test_a_footer_written_by_the_model_is_removed(string $footer): void
    {
        $answer = 'По данным 1С для склада «Гипермаркет Казань»: 6387 позиций.';

        $this->assertSame($answer, $this->strip($answer.$footer));
    }

    public function test_repeated_footers_are_all_removed(): void
    {
        $answer = 'Позиций 6387, из них 1180 закончилось.';
        $doubled = $answer."\n\n---\n*Источник данных:* 1С\n\n---\n*Источник данных:* 1С";

        $this->assertSame($answer, $this->strip($doubled));
    }

    /**
     * Снимается только хвост. Упоминание источника внутри ответа — это
     * требование правил и часть смысла, а не дубль подписи.
     */
    /**
     * Последний абзац, который лишь начинается со слова «Источник», подписью не является:
     * после слова нет двоеточия.
     */
    public function test_a_closing_sentence_that_starts_with_the_word_is_kept(): void
    {
        $answer = "Выручка выросла.\n\nИсточник роста — алкогольная продукция.";

        $this->assertSame($answer, $this->strip($answer));
    }

    public function test_the_source_named_inside_a_sentence_is_kept(): void
    {
        $answer = 'По данным 1С на складе 6387 позиций.';

        $this->assertSame($answer, $this->strip($answer."\n\n---\n*Источник данных:* 1С"));
    }
}
