<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\Currency;
use App\Support\NumberFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Числа, даты и деньги в ответе — одним местом и по языку ответа.
 */
class NumberFormatTest extends TestCase
{
    protected function tearDown(): void
    {
        Currency::forget();
        app()->setLocale('ru');

        parent::tearDown();
    }

    /** @return array<string, array{0: float, 1: int, 2: string, 3: string}> */
    public static function numbers(): array
    {
        return [
            'ru thousands' => [1234.5, 2, 'ru', '1 234,50'],
            'en thousands' => [1234.5, 2, 'en', '1,234.50'],
            'tg thousands' => [1234.5, 2, 'tg', '1 234,50'],
            'ru millions' => [26295637.0, 0, 'ru', '26 295 637'],
            'en millions' => [26295637.0, 0, 'en', '26,295,637'],
            'ru small' => [12.0, 2, 'ru', '12,00'],
            'en small' => [12.0, 2, 'en', '12.00'],
            'ru negative' => [-1234.56, 2, 'ru', '-1 234,56'],
            'en negative' => [-1234.56, 2, 'en', '-1,234.56'],
            'unknown language falls back to russian' => [1234.5, 2, 'de', '1 234,50'],
        ];
    }

    #[DataProvider('numbers')]
    public function test_numbers_follow_the_language(float $value, int $decimals, string $language, string $expected): void
    {
        $this->assertSame($expected, NumberFormat::number($value, $decimals, $language));
    }

    public function test_the_language_of_the_application_is_used_when_none_is_given(): void
    {
        app()->setLocale('en');
        $this->assertSame('1,234.50', NumberFormat::number(1234.5));

        app()->setLocale('ru');
        $this->assertSame('1 234,50', NumberFormat::number(1234.5));
    }

    public function test_a_non_breaking_space_can_be_asked_for_in_russian_and_tajik_but_not_in_english(): void
    {
        $this->assertSame("1\u{00A0}234,50", NumberFormat::number(1234.5, 2, 'ru', "\u{00A0}"));
        $this->assertSame("1\u{00A0}234,50", NumberFormat::number(1234.5, 2, 'tg', "\u{00A0}"));
        $this->assertSame('1,234.50', NumberFormat::number(1234.5, 2, 'en', "\u{00A0}"));
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function dates(): array
    {
        return [
            'ru' => ['2026-12-07', 'ru', '07.12.2026'],
            'tg' => ['2026-12-07', 'tg', '07.12.2026'],
            'en' => ['2026-12-07', 'en', '2026-12-07'],
            'ru with time' => ['2026-12-07 14:30:00', 'ru', '07.12.2026'],
            'en with time' => ['2026-12-07T14:30:00', 'en', '2026-12-07'],
        ];
    }

    #[DataProvider('dates')]
    public function test_dates_follow_the_language(string $iso, string $language, string $expected): void
    {
        $this->assertSame($expected, NumberFormat::date($iso, $language));
    }

    public function test_the_decimal_separator_and_a_localized_decimal(): void
    {
        $this->assertSame(',', NumberFormat::decimalSeparator('ru'));
        $this->assertSame(',', NumberFormat::decimalSeparator('tg'));
        $this->assertSame('.', NumberFormat::decimalSeparator('en'));
        $this->assertSame('12,5', NumberFormat::localizedDecimal('12.5', 'ru'));
        $this->assertSame('12.5', NumberFormat::localizedDecimal('12.5', 'en'));
        $this->assertSame('без чисел', NumberFormat::localizedDecimal('без чисел', 'ru'));
    }

    public function test_money_carries_the_currency_word_of_the_language(): void
    {
        config(['one-c.currency' => 'TJS']);
        Currency::forget();

        $this->assertSame('1 234,50 сомони', NumberFormat::money(1234.5, 2, 'ru'));
        $this->assertSame('1,234.50 somoni', NumberFormat::money(1234.5, 2, 'en'));
        $this->assertSame('1 234,50 сомонӣ', NumberFormat::money(1234.5, 2, 'tg'));
    }

    public function test_a_sign_currency_does_not_change_with_the_language(): void
    {
        config(['one-c.currency' => 'RUB']);
        Currency::forget();

        $this->assertSame('1 234,50 ₽', NumberFormat::money(1234.5, 2, 'ru'));
        $this->assertSame('1,234.50 ₽', NumberFormat::money(1234.5, 2, 'en'));
    }

    public function test_without_a_currency_money_is_just_a_number(): void
    {
        config(['one-c.currency' => '']);
        Currency::forget();

        $this->assertSame('1,234.50', NumberFormat::money(1234.5, 2, 'en'));
    }
}
