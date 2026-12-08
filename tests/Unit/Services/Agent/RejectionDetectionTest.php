<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\AgentService;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Отказ узнаётся по тому, ЧЕМ стал ответ, а не по тому, изменился ли он.
 *
 * Прежняя редакция сравнивала префиксы: «проверенный текст не начинается
 * с исходного — значит отклонён». Допущение держалось, пока проверка
 * только дописывала оговорки. Стоило появиться шагу, который убирает
 * текст из середины — зачистке служебных имён полей, — и верный ответ
 * стал объявляться отклонённым: пользователь видел его красным, как
 * ошибку, вперемешку с сообщением о сбое.
 */
final class RejectionDetectionTest extends TestCase
{
    private function isRejection(string $verified, string $original): bool
    {
        $method = new ReflectionMethod(app(AgentService::class), 'isRejection');

        return (bool) $method->invoke(app(AgentService::class), $verified, $original);
    }

    #[DataProvider('editsThatAreNotRejections')]
    public function test_an_edited_answer_is_not_a_rejection(string $verified, string $original): void
    {
        $this->assertFalse(
            $this->isRejection($verified, $original),
            'правка текста принята за отказ — пользователь увидит верный ответ как ошибку',
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function editsThatAreNotRejections(): array
    {
        $original = 'На складах 5 позиций с риском (stockout_risk_positions), из них кетчуп.';

        return [
            // Ровно тот случай, что сломался вживую: имя поля вырезано
            // из середины, и префикс перестал совпадать.
            'снято служебное имя' => [
                'На складах 5 позиций с риском, из них кетчуп.',
                $original,
            ],
            'дописана оговорка' => [
                $original."\n\n*Период:* данные загружены по 13 августа.",
                $original,
            ],
            'числа приведены к русскому виду' => [
                'Выручка 108 552 644,56 ₽.',
                'Выручка 108552644.56 RUB.',
            ],
            'ответ не менялся' => [$original, $original],
        ];
    }

    /**
     * Настоящий отказ — когда рубеж заменил ответ целиком на наш
     * собственный текст.
     */
    public function test_a_replaced_answer_is_a_rejection(): void
    {
        $this->assertTrue($this->isRejection(
            'У меня нет данных по этому запросу.',
            'Выручка составила 42 000 000 ₽, из них половина — выдумка.',
        ));
    }

    /**
     * Ответ, в котором лишь упомянуто «нет данных», отказом не является:
     * сравнение точное, а не по вхождению.
     */
    public function test_a_mention_of_missing_data_is_not_a_rejection(): void
    {
        $this->assertFalse($this->isRejection(
            'По этому складу продаж нет, хотя остаток есть — это не отсутствие данных.',
            'По этому складу продаж нет, хотя остаток есть — это не отсутствие данных.',
        ));
    }

    /**
     * Пустой исходный ответ отказом не считается: модель ничего
     * не сказала, и заменять было нечего.
     */
    public function test_an_empty_original_is_not_a_rejection(): void
    {
        $this->assertFalse($this->isRejection('У меня нет данных по этому запросу.', '   '));
    }
}
