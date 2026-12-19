<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\DateLabel;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Время на карточках и в таблицах: «Сегодня, 09:40», «Вчера, 17:30», «16 дек, 14:00» — в поясе компании, а не сервера.
 */
final class DateLabelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['one-c.sqlserver.timezone' => 'Asia/Dushanbe']);
        // 10:00 в Душанбе (UTC+5) 19 декабря 2026.
        Carbon::setTestNow(Carbon::parse('2026-12-19 05:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_today_yesterday_and_older_dates(): void
    {
        $this->assertSame('Сегодня, 09:40', DateLabel::moment(Carbon::parse('2026-12-19 04:40:00', 'UTC')));
        $this->assertSame('Вчера, 17:30', DateLabel::moment(Carbon::parse('2026-12-18 12:30:00', 'UTC')));
        $this->assertSame('16 дек, 14:00', DateLabel::moment(Carbon::parse('2026-12-16 09:00:00', 'UTC')));
        $this->assertSame('5 мар 2025, 08:05', DateLabel::moment(Carbon::parse('2025-03-05 03:05:00', 'UTC')), 'Другой год называется.');
        $this->assertSame('—', DateLabel::moment(null));
    }

    public function test_the_day_is_the_company_day_not_the_utc_day(): void
    {
        // 22:30 по Душанбе 18 декабря — это 17:30 UTC того же дня; а 00:30 по Душанбе 19-го — ещё 18-е по UTC.
        $this->assertSame('Сегодня, 00:30', DateLabel::moment(Carbon::parse('2026-12-18 19:30:00', 'UTC')));
        $this->assertSame('Вчера, 23:30', DateLabel::moment(Carbon::parse('2026-12-18 18:30:00', 'UTC')));
    }

    public function test_the_inline_form_reads_in_the_middle_of_a_sentence(): void
    {
        $this->assertSame('сегодня 09:40', DateLabel::inline(Carbon::parse('2026-12-19 04:40:00', 'UTC')));
        $this->assertSame('вчера 17:30', DateLabel::inline(Carbon::parse('2026-12-18 12:30:00', 'UTC')));
        $this->assertSame('16 дек 14:00', DateLabel::inline(Carbon::parse('2026-12-16 09:00:00', 'UTC')));
    }
}
