<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\TabSeparated;
use PHPUnit\Framework\TestCase;

/**
 * Значения для вставки формата TabSeparated: ни одно не должно сдвинуть столбцы или потерять знаки.
 */
class TabSeparatedTest extends TestCase
{
    public function test_a_tab_a_newline_and_a_backslash_cannot_break_the_row(): void
    {
        $row = TabSeparated::row(["с\tтабом", "с\nпереносом", 'слэш \\ и \\t', 'обычная']);

        $this->assertSame('с\\tтабом'."\t".'с\\nпереносом'."\t".'слэш \\\\ и \\\\t'."\t".'обычная', $row);
        $this->assertSame(3, substr_count($row, "\t"), 'Значение добавило лишний разделитель.');
        $this->assertStringNotContainsString("\n", $row);
    }

    public function test_null_is_the_marker_and_an_empty_string_is_not(): void
    {
        $this->assertSame('\\N', TabSeparated::cell(null));
        $this->assertSame('', TabSeparated::cell(''));
    }

    public function test_a_float_keeps_every_digit_php_would_cut(): void
    {
        // (string) 123456789.123456 даёт «123456789.12346» — так терялись знаки.
        $this->assertSame('123456789.123456', TabSeparated::cell(123456789.123456));
        $this->assertSame('0.30000000000000004', TabSeparated::cell(0.1 + 0.2));
        $this->assertSame(123456789.123456, (float) TabSeparated::cell(123456789.123456));
    }

    public function test_special_numbers_are_not_written_as_values(): void
    {
        $this->assertSame('\\N', TabSeparated::cell(NAN));
        $this->assertSame('\\N', TabSeparated::cell(INF));
        $this->assertSame('0', TabSeparated::cell(0.0));
        $this->assertSame('42', TabSeparated::cell(42));
        $this->assertSame('1', TabSeparated::cell(true));
    }

    public function test_unicode_survives_and_a_null_byte_does_not(): void
    {
        $this->assertSame('ёЁ 😀 «кавычки»', TabSeparated::cell('ёЁ 😀 «кавычки»'));
        $this->assertSame('ab', TabSeparated::cell("a\0b"));
    }
}
