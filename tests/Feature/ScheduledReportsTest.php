<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\ScheduledReportMail;
use App\Models\ScheduledReport;
use App\Models\ScheduledReportRun;
use App\Models\User;
use App\Services\Alerts\MailDelivery;
use App\Services\Alerts\Notices;
use App\Services\Alerts\ReportRunner;
use App\Services\Alerts\ScheduleSlots;
use App\Services\Dashboards\DashboardExporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Support\ScriptedPivotTool;
use Tests\Support\UsesScriptedPivot;
use Tests\TestCase;

/**
 * Отчёты по расписанию: запрос под правами владельца, таблица в приложении и в письме, идемпотентный запуск.
 *
 * Отчёт «выполнен», когда витрина ответила: строки есть или за период честно нет. Сбой источника и закрытые данные
 * запуск фиксируют, но отчётом-выполненным не считают, и письмо о них не уходит.
 */
final class ScheduledReportsTest extends TestCase
{
    use RefreshDatabase;
    use UsesScriptedPivot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareScriptedPivot();
        Mail::fake();
        // В тестах драйвер почты «array», который письма не доставляет; доставку проверяют отдельные тесты.
        config(['mail.default' => 'smtp']);
    }

    protected function tearDown(): void
    {
        $this->releaseScriptedPivot();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function report(User $owner, array $overrides = []): ScheduledReport
    {
        return ScheduledReport::factory()->create($overrides + ['user_id' => $owner->getKey(), 'created_at' => '2026-12-10 00:00:00']);
    }

    private function runCommand(string $at, string $arguments = ''): void
    {
        Carbon::setTestNow($at);
        $this->artisan(trim('reports:run '.$arguments))->assertSuccessful();
    }

    /**
     * @return array<string, mixed>
     */
    private function form(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Выручка по категориям за вчера',
            'measures' => ['sales:revenue'],
            'dimension' => 'category',
            'period' => 'yesterday',
            'limit' => 20,
            'frequency' => 'daily',
            'run_time' => '08:00',
            'channels' => ['in_app', 'mail'],
        ];
    }

    // ---------------------------------------------------------------- запуск и письмо

    public function test_the_report_mail_carries_the_same_rows_as_a_csv_attachment_with_real_numbers(): void
    {
        $owner = $this->userWithRole('admin');
        $run = $this->app->make(ReportRunner::class)->run($this->report($owner, ['name' => 'Выручка по категориям']));

        $mail = new ScheduledReportMail($run->load('report'));
        $attachments = $mail->attachments();

        $this->assertCount(1, $attachments);
        $csv = (string) app(DashboardExporter::class)->csv((array) $run->result['export']);
        $this->assertStringContainsString('Молочка;1000', $csv);
        $this->assertStringContainsString('Итого;1600', $csv);
        $this->assertSame(1, substr_count($mail->render(), 'Молочка'), 'Таблица в теле письма осталась.');
    }

    public function test_a_run_stores_the_table_sends_the_mail_to_the_owner_and_marks_the_report_done(): void
    {
        $owner = $this->userWithRole('marketer');
        $report = $this->report($owner);

        $run = $this->app->make(ReportRunner::class)->run($report);

        $this->assertSame('ok', $run->status);
        $this->assertSame(2, $run->rows_count);
        $this->assertSame(['Категория', 'Выручка'], array_column($run->result['columns'], 'label'));
        $this->assertSame([['Молочка', '1 000,00'], ['Хлеб', '600,00']], $run->result['rows']);
        $this->assertSame(['Итого', '1 600,00'], $run->result['footer']);
        $this->assertSame('вчера', $run->result['period']);
        $this->assertNotNull($run->mail_sent_at);
        $this->assertNull($run->mail_error);
        $this->assertNotNull($report->refresh()->last_run_at);

        Mail::assertSent(ScheduledReportMail::class, 1);
        Mail::assertSent(ScheduledReportMail::class, fn (ScheduledReportMail $mail): bool => $mail->hasTo($owner->email));
    }

    public function test_the_mail_has_the_result_table_in_the_body_and_no_attachments(): void
    {
        $owner = $this->userWithRole('marketer');
        $run = $this->app->make(ReportRunner::class)->run($this->report($owner, ['name' => 'Утренняя выручка']));

        $mail = new ScheduledReportMail($run->load('report'));
        $html = $mail->render();

        $this->assertStringContainsString('Утренняя выручка', $html);
        $this->assertStringContainsString('<table', $html);
        $this->assertStringContainsString('Молочка', $html);
        $this->assertStringContainsString('1 000,00', $html);
        $this->assertStringContainsString('Итого', $html);
        $this->assertStringContainsString('Как получено', $html);
        $this->assertCount(1, $mail->attachments(), 'Вложение CSV с теми же строками.');
        $this->assertSame('Отчёт: Утренняя выручка', $mail->envelope()->subject);
    }

    /**
     * Найдено при проверке на песочнице: письмо печатало время по UTC приложения («09:03»), а страницы — по поясу компании
     * («14:03»). Пять часов разницы в письме «Сформирован…» вводят в заблуждение.
     */
    public function test_the_mail_shows_the_time_in_the_company_time_zone_not_in_utc(): void
    {
        config(['one-c.sqlserver.timezone' => 'Asia/Dushanbe']);
        $owner = $this->userWithRole('marketer');
        $run = $this->app->make(ReportRunner::class)->run($this->report($owner));
        $run->forceFill(['ran_at' => Carbon::parse('2026-12-18 09:03:00', 'UTC')])->save();

        $html = (new ScheduledReportMail($run->fresh()->load('report')))->render();

        $this->assertStringContainsString('Сформирован 18.12.2026 14:03', $html);
        $this->assertStringNotContainsString('Сформирован 18.12.2026 09:03', $html);
    }

    /**
     * Найдено по снимку страницы: строка «Итого» стояла вне разметки таблицы (без отступов, значения не под своими
     * столбцами), а у единственной строки итог просто повторял её.
     */
    public function test_the_report_page_uses_one_table_layout_and_shows_totals_only_for_several_rows(): void
    {
        $owner = $this->userWithRole('marketer');
        $report = $this->report($owner);

        $this->actingAs($owner)->get(route('alerts.reports.show', $report));
        $this->app->make(ReportRunner::class)->run($report);

        $many = $this->actingAs($owner)->get(route('alerts.reports.show', $report))->assertOk();
        $many->assertSee('<table class="dt">', false)->assertSee('<tfoot>', false)->assertSee('Итого');

        $this->useTool(static fn (): array => ScriptedPivotTool::byCategory([['category' => 'Молочка', 'revenue' => 1000.0, 'share_percent' => 100.0]]));
        $report->runs()->delete();
        $this->app->make(ReportRunner::class)->run($report->fresh());

        $this->actingAs($owner)->get(route('alerts.reports.show', $report))->assertOk()->assertDontSee('<tfoot>', false);
    }

    public function test_a_data_quality_caveat_of_the_result_reaches_the_report_notes(): void
    {
        $owner = $this->userWithRole('marketer');
        $this->useTool(static fn (): array => ScriptedPivotTool::byCategory(null, ['data_checks' => [
            ['id' => 'zero_cost', 'status' => 'warn', 'handled' => 'flagged', 'detail' => 'Себестоимость не заведена в строках с 11,5 % выручки: маржа завышена.', 'affects' => ['margin']],
            ['id' => 'virtual_stock', 'status' => 'pass', 'handled' => 'none', 'detail' => 'Виртуальных остатков нет.', 'affects' => []],
        ]]));

        $run = $this->app->make(ReportRunner::class)->run($this->report($owner));
        $notes = (array) ($run->result['notes'] ?? []);

        $this->assertContains('Себестоимость не заведена в строках с 11,5 % выручки: маржа завышена.', $notes);
        $this->assertNotContains('Виртуальных остатков нет.', $notes);
    }

    public function test_a_large_result_is_capped_in_the_snapshot_and_the_mail_says_so(): void
    {
        $rows = [];

        for ($i = 1; $i <= 150; $i++) {
            $rows[] = ['category' => 'Категория '.$i, 'revenue' => (float) $i];
        }

        $this->useTool(static fn (): array => ScriptedPivotTool::byCategory($rows));

        $run = $this->app->make(ReportRunner::class)->run($this->report($this->userWithRole('marketer')));

        $this->assertSame(150, $run->rows_count);
        $this->assertCount(100, $run->result['rows']);
        $this->assertTrue($run->result['truncated']);
        $this->assertStringContainsString('Показаны первые 100 строк из 150', (new ScheduledReportMail($run->load('report')))->render());
    }

    public function test_an_empty_period_is_a_report_and_a_mail_that_say_there_are_no_rows(): void
    {
        $this->useTool(static fn (): array => ScriptedPivotTool::byCategory([]));
        $report = $this->report($this->userWithRole('marketer'));

        $run = $this->app->make(ReportRunner::class)->run($report);

        $this->assertSame('empty', $run->status);
        $this->assertSame(0, $run->rows_count);
        $this->assertNotNull($report->refresh()->last_run_at, 'Пустота — ответ витрины: отчёт выполнен.');
        Mail::assertSent(ScheduledReportMail::class, 1);
        $this->assertStringContainsString('не ноль продаж', (new ScheduledReportMail($run->load('report')))->render());
        $this->assertStringNotContainsString('<table', (new ScheduledReportMail($run->load('report')))->render());
    }

    public function test_a_source_outage_is_recorded_without_a_mail_and_does_not_mark_the_report_done(): void
    {
        $this->useTool(static fn (): array => ScriptedPivotTool::outage());
        $report = $this->report($this->userWithRole('marketer'));

        $run = $this->app->make(ReportRunner::class)->run($report);

        $this->assertSame('unverified', $run->status);
        $this->assertNull($run->rows_count, 'Строк нет — не ноль.');
        $this->assertNull($run->result);
        $this->assertStringContainsString('Проверить не удалось', (string) $run->error);
        $this->assertNull($report->refresh()->last_run_at);
        Mail::assertNothingSent();
    }

    public function test_closed_data_is_recorded_as_forbidden_and_the_tool_is_not_called(): void
    {
        $report = $this->report($this->userWithRole('client'));

        $run = $this->app->make(ReportRunner::class)->run($report);

        $this->assertSame('forbidden', $run->status);
        $this->assertSame([], $this->tool->calls);
        Mail::assertNothingSent();
    }

    public function test_the_report_is_built_under_the_owners_rights(): void
    {
        $owner = $this->userWithRole('category-manager', 'Книга');

        $this->app->make(ReportRunner::class)->run($this->report($owner));

        $this->assertSame($owner->getKey(), $this->tool->calls[0]['user_id']);
        $this->assertSame(['Книга'], $this->tool->calls[0]['categories']);
    }

    public function test_a_mail_failure_is_recorded_and_the_run_stays_done(): void
    {
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('Connection refused'));
        $report = $this->report($this->userWithRole('marketer'));

        $run = $this->app->make(ReportRunner::class)->run($report);

        $this->assertSame('ok', $run->status);
        $this->assertNull($run->mail_sent_at);
        $this->assertSame('Connection refused', $run->mail_error);
        $this->assertNotNull($report->refresh()->last_run_at, 'Сбой письма не отменяет выполненный отчёт.');
        $this->assertNotNull($run->result, 'Результат остался в приложении.');
    }

    public function test_without_the_mail_channel_nothing_is_sent(): void
    {
        $run = $this->app->make(ReportRunner::class)->run($this->report($this->userWithRole('marketer'), ['channels' => ['in_app']]));

        $this->assertSame('ok', $run->status);
        Mail::assertNothingSent();
    }

    // ---------------------------------------------------------------- расписание и идемпотентность

    public function test_a_daily_report_runs_once_per_slot(): void
    {
        $report = $this->report($this->userWithRole('marketer'), ['frequency' => 'daily', 'run_time' => '08:00']);

        $this->runCommand('2026-12-18 07:59:00');   // место 08:00 вчера уже прошло после создания: наверстывается один раз
        $this->assertSame(1, ScheduledReportRun::query()->count());

        $this->runCommand('2026-12-18 08:00:00');
        $this->assertSame(2, ScheduledReportRun::query()->count());

        $this->runCommand('2026-12-18 08:30:00');
        $this->runCommand('2026-12-18 20:00:00');
        $this->assertSame(2, ScheduledReportRun::query()->count(), 'Повторные запуски в тот же день ничего не строят.');

        $this->runCommand('2026-12-19 08:00:00');
        $this->assertSame(3, ScheduledReportRun::query()->count());
        $this->assertSame('2026-12-19 08:00:00', $report->refresh()->last_run_at->format('Y-m-d H:i:s'));
        Mail::assertSent(ScheduledReportMail::class, 3);
    }

    public function test_a_new_report_does_not_catch_up_the_slot_before_its_creation(): void
    {
        Carbon::setTestNow('2026-12-18 10:00:00');
        $this->report($this->userWithRole('marketer'), ['frequency' => 'daily', 'run_time' => '08:00', 'created_at' => '2026-12-18 10:00:00']);

        $this->runCommand('2026-12-18 10:30:00');
        $this->assertSame(0, ScheduledReportRun::query()->count());

        $this->runCommand('2026-12-19 08:00:00');
        $this->assertSame(1, ScheduledReportRun::query()->count());
    }

    public function test_a_weekly_report_waits_for_its_weekday(): void
    {
        $this->report($this->userWithRole('marketer'), ['frequency' => 'weekly', 'weekday' => 1, 'run_time' => '08:00', 'last_run_at' => '2026-12-14 08:00:00']);

        $this->runCommand('2026-12-18 10:30:00');   // пятница: понедельник уже был
        $this->runCommand('2026-12-20 10:30:00');
        $this->assertSame(0, ScheduledReportRun::query()->count());

        $this->runCommand('2026-12-21 07:59:00');
        $this->assertSame(0, ScheduledReportRun::query()->count());

        $this->runCommand('2026-12-21 08:00:00');   // понедельник
        $this->assertSame(1, ScheduledReportRun::query()->count());

        $this->runCommand('2026-12-22 08:00:00');
        $this->assertSame(1, ScheduledReportRun::query()->count());
    }

    public function test_a_monthly_report_runs_on_its_day_of_month(): void
    {
        $this->report($this->userWithRole('marketer'), ['frequency' => 'monthly', 'month_day' => 5, 'run_time' => '08:00', 'last_run_at' => '2026-12-05 08:00:00']);

        $this->runCommand('2027-01-04 12:00:00');
        $this->assertSame(0, ScheduledReportRun::query()->count());

        $this->runCommand('2027-01-05 08:00:00');
        $this->assertSame(1, ScheduledReportRun::query()->count());

        $this->runCommand('2027-01-20 08:00:00');
        $this->assertSame(1, ScheduledReportRun::query()->count());

        $this->runCommand('2027-02-05 09:00:00');
        $this->assertSame(2, ScheduledReportRun::query()->count());
    }

    public function test_the_slot_calculation_for_weekly_and_monthly(): void
    {
        $now = Carbon::parse('2026-12-18 10:30:00');   // пятница
        $weekly = new ScheduledReport(['frequency' => 'weekly', 'weekday' => 1, 'run_time' => '08:00']);
        $weeklyLater = new ScheduledReport(['frequency' => 'weekly', 'weekday' => 7, 'run_time' => '08:00']);
        $monthlyFirst = new ScheduledReport(['frequency' => 'monthly', 'month_day' => 1, 'run_time' => '08:00']);
        $monthlyLater = new ScheduledReport(['frequency' => 'monthly', 'month_day' => 20, 'run_time' => '08:00']);

        $this->assertSame('2026-12-14 08:00:00', ScheduleSlots::latestForReport($weekly, $now)->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-13 08:00:00', ScheduleSlots::latestForReport($weeklyLater, $now)->format('Y-m-d H:i:s'), 'Воскресенье этой недели ещё не наступило — последнее было неделей раньше.');
        $this->assertSame('2026-12-01 08:00:00', ScheduleSlots::latestForReport($monthlyFirst, $now)->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-20 08:00:00', ScheduleSlots::latestForReport($monthlyLater, $now)->format('Y-m-d H:i:s'));
    }

    public function test_a_failed_report_is_retried_at_most_three_times_per_slot_and_then_succeeds_later(): void
    {
        $outage = true;
        $this->useTool(function () use (&$outage): array {
            return $outage ? ScriptedPivotTool::outage() : ScriptedPivotTool::byCategory();
        });
        $report = $this->report($this->userWithRole('marketer'), ['frequency' => 'daily', 'run_time' => '08:00', 'last_run_at' => '2026-12-17 08:00:00']);

        foreach (['08:00', '09:00', '10:00', '11:00', '12:00'] as $time) {
            $this->runCommand('2026-12-18 '.$time.':00');
        }

        $this->assertSame(3, ScheduledReportRun::query()->where('status', 'unverified')->count(), 'Три попытки на место расписания, не больше.');
        $this->assertSame('2026-12-17 08:00:00', $report->refresh()->last_run_at->format('Y-m-d H:i:s'), 'Выполненным отчёт не считается.');
        Mail::assertNothingSent();

        $outage = false;
        $this->runCommand('2026-12-19 08:00:00');

        $this->assertSame(1, ScheduledReportRun::query()->where('status', 'ok')->count());
        Mail::assertSent(ScheduledReportMail::class, 1);
    }

    public function test_the_failed_attempt_is_retried_when_the_source_returns_within_the_slot(): void
    {
        $outage = true;
        $this->useTool(function () use (&$outage): array {
            return $outage ? ScriptedPivotTool::outage() : ScriptedPivotTool::byCategory();
        });
        $report = $this->report($this->userWithRole('marketer'), ['frequency' => 'daily', 'run_time' => '08:00', 'last_run_at' => '2026-12-17 08:00:00']);

        $this->runCommand('2026-12-18 08:00:00');
        $outage = false;
        $this->runCommand('2026-12-18 09:00:00');

        $this->assertSame(['ok', 'unverified'], ScheduledReportRun::query()->orderByDesc('id')->pluck('status')->all());
        $this->assertSame('2026-12-18 09:00:00', $report->refresh()->last_run_at->format('Y-m-d H:i:s'));
    }

    public function test_inactive_reports_do_not_run_and_force_and_report_options_work(): void
    {
        $owner = $this->userWithRole('marketer');
        $inactive = $this->report($owner, ['is_active' => false]);
        $active = $this->report($owner, ['last_run_at' => '2026-12-18 08:00:00']);

        $this->runCommand('2026-12-18 10:30:00');
        $this->assertSame(0, ScheduledReportRun::query()->count());

        $this->runCommand('2026-12-18 10:30:00', '--report='.$active->getKey().' --force');
        $this->assertSame(1, ScheduledReportRun::query()->where('report_id', $active->getKey())->count());

        $this->runCommand('2026-12-18 10:31:00', '--report='.$inactive->getKey().' --force');
        $this->assertSame(0, ScheduledReportRun::query()->where('report_id', $inactive->getKey())->count());
    }

    // ---------------------------------------------------------------- страницы

    public function test_creating_a_report_stores_the_spec_and_the_schedule(): void
    {
        $owner = $this->userWithRole('category-manager', 'Книга');

        $this->actingAs($owner)->post(route('alerts.reports.store'), $this->form(['frequency' => 'weekly', 'weekday' => 3, 'run_time' => '07:30', 'store' => 'Магазин 5', 'measures' => ['sales:revenue', 'sales:orders_count']]))
            ->assertRedirect();

        $report = ScheduledReport::query()->firstOrFail();
        $this->assertSame($owner->getKey(), $report->user_id);
        $this->assertSame('weekly', $report->frequency);
        $this->assertSame(3, $report->weekday);
        $this->assertNull($report->month_day);
        $this->assertSame('07:30', $report->run_time);
        $this->assertSame(['in_app', 'mail'], $report->channels);
        $this->assertSame(['revenue', 'orders_count'], $report->spec['arguments']['measures']);
        $this->assertSame(['category'], $report->spec['arguments']['dimensions']);
        $this->assertSame('yesterday', $report->spec['arguments']['period']);
        $this->assertSame('warehouse', $report->spec['arguments']['filters'][0]['column']);
        $this->assertNull($report->last_run_at, 'Создание отчёта его не запускает: первый запуск по расписанию или кнопкой.');
        $this->assertSame([], $this->tool->calls);
    }

    public function test_the_report_form_is_validated(): void
    {
        $this->actingAs($this->userWithRole('marketer'));

        $this->post(route('alerts.reports.store'), $this->form(['name' => '']))->assertSessionHasErrors('name');
        $this->post(route('alerts.reports.store'), $this->form(['measures' => []]))->assertSessionHasErrors('measures');
        $this->post(route('alerts.reports.store'), $this->form(['frequency' => 'weekly', 'weekday' => null]))->assertSessionHasErrors('weekday');
        $this->post(route('alerts.reports.store'), $this->form(['frequency' => 'monthly', 'month_day' => 31]))->assertSessionHasErrors('month_day');
        $this->post(route('alerts.reports.store'), $this->form(['run_time' => '8 утра']))->assertSessionHasErrors('run_time');
        $this->post(route('alerts.reports.store'), $this->form(['channels' => []]))->assertSessionHasErrors('channels');
        $this->post(route('alerts.reports.store'), $this->form(['measures' => ['sales:revenue', 'stock:quantity'], 'dimension' => '']))->assertSessionHasErrors('measures');
        $this->post(route('alerts.reports.store'), $this->form(['dimension' => 'nonexistent']))->assertSessionHasErrors('measures');

        $this->assertSame(0, ScheduledReport::query()->count());
    }

    public function test_a_role_without_analytics_cannot_create_a_report(): void
    {
        $this->actingAs($this->userWithRole('client'))->post(route('alerts.reports.store'), $this->form())->assertSessionHasErrors('measures');

        $this->assertSame(0, ScheduledReport::query()->count());
    }

    public function test_run_now_shows_the_result_in_the_app(): void
    {
        $owner = $this->userWithRole('marketer');
        $report = $this->report($owner, ['name' => 'Утренняя выручка']);

        $this->actingAs($owner)->post(route('alerts.reports.run', $report))->assertRedirect();

        $run = ScheduledReportRun::query()->firstOrFail();
        $this->actingAs($owner)->get(route('alerts.reports.show', ['report' => $report, 'run' => $run->getKey()]))
            ->assertOk()
            ->assertSee('Утренняя выручка')
            ->assertSee('Молочка')
            ->assertSee('1 000,00')
            ->assertSee('Итого')
            ->assertSee('письмо отправлено')
            ->assertSee('Как получено');
    }

    public function test_the_report_page_shows_an_unverified_run_as_such_and_not_as_an_empty_table(): void
    {
        $owner = $this->userWithRole('marketer');
        $report = $this->report($owner);
        $this->useTool(static fn (): array => ScriptedPivotTool::outage());
        $this->app->make(ReportRunner::class)->run($report);

        $this->actingAs($owner)->get(route('alerts.reports.show', $report))
            ->assertOk()
            ->assertSee('Проверить не удалось')
            ->assertDontSee('Итого');
    }

    public function test_toggle_and_delete_a_report(): void
    {
        $owner = $this->userWithRole('marketer');
        $report = $this->report($owner);
        $this->app->make(ReportRunner::class)->run($report);

        $this->actingAs($owner)->post(route('alerts.reports.toggle', $report))->assertRedirect(route('alerts.index'));
        $this->assertFalse($report->refresh()->is_active);

        $this->actingAs($owner)->delete(route('alerts.reports.destroy', $report))->assertRedirect(route('alerts.index'));
        $this->assertSame(0, ScheduledReport::query()->count());
        $this->assertSame(0, ScheduledReportRun::query()->count(), 'Запуски удаляются вместе с отчётом.');
    }

    public function test_the_alerts_page_shows_the_reports_with_their_schedule_and_last_run(): void
    {
        $owner = $this->userWithRole('marketer');
        $report = $this->report($owner, ['name' => 'Недельный отчёт', 'frequency' => 'weekly', 'weekday' => 1, 'run_time' => '08:00']);
        $this->app->make(ReportRunner::class)->run($report);

        $this->actingAs($owner)->get(route('alerts.index'))
            ->assertOk()
            ->assertSee('Недельный отчёт')
            ->assertSee('По понедельникам, 08:00')
            ->assertSee('Готово');
    }

    public function test_the_report_form_opens_for_a_role_with_analytics_and_explains_the_refusal_to_a_client(): void
    {
        $this->actingAs($this->userWithRole('marketer'))->get(route('alerts.reports.create'))
            ->assertOk()
            ->assertSee('Новый отчёт')
            ->assertSee('Выручка')
            ->assertSee('Количество чеков')
            ->assertSee('Ежемесячно');

        $this->actingAs($this->userWithRole('client'))->get(route('alerts.reports.create'))
            ->assertOk()
            ->assertSee('Ваша роль не открывает аналитику продаж')
            ->assertDontSee('Количество чеков');
    }

    public function test_the_page_of_a_report_without_runs_says_it_has_not_run_yet(): void
    {
        $owner = $this->userWithRole('marketer');
        $report = $this->report($owner);

        $this->actingAs($owner)->get(route('alerts.reports.show', $report))
            ->assertOk()
            ->assertSee('Отчёт ещё не запускался')
            ->assertSee('Запусков ещё не было');
    }

    public function test_a_run_of_another_report_cannot_be_opened_through_this_page(): void
    {
        $owner = $this->userWithRole('marketer');
        $mine = $this->report($owner, ['name' => 'Мой отчёт']);
        $foreign = $this->report($this->userWithRole('marketer'), ['name' => 'Чужой отчёт']);
        $foreignRun = $this->app->make(ReportRunner::class)->run($foreign);

        $this->actingAs($owner)->get(route('alerts.reports.show', ['report' => $mine, 'run' => $foreignRun->getKey()]))
            ->assertOk()
            ->assertDontSee('Молочка')
            ->assertSee('Отчёт ещё не запускался');
    }

    public function test_only_the_latest_runs_of_a_report_are_kept(): void
    {
        $report = $this->report($this->userWithRole('marketer'));
        ScheduledReportRun::factory()->count(70)->create(['report_id' => $report->getKey(), 'ran_at' => '2026-12-01 08:00:00']);

        $run = $this->app->make(ReportRunner::class)->run($report);

        $this->assertSame(ReportRunner::KEEP_RUNS, ScheduledReportRun::query()->where('report_id', $report->getKey())->count());
        $this->assertTrue(ScheduledReportRun::query()->whereKey($run->getKey())->exists(), 'Только что построенный запуск не стирается.');
    }

    public function test_a_report_is_built_within_minutes_of_its_time_not_at_the_next_full_hour(): void
    {
        $this->useTool(fn (): array => ScriptedPivotTool::byCategory());
        $report = $this->report($this->userWithRole('marketer'), ['frequency' => 'daily', 'run_time' => '00:14', 'last_run_at' => '2026-12-18 00:14:00']);

        $this->runCommand('2026-12-19 00:10:00');
        $this->assertSame(0, ScheduledReportRun::query()->count(), 'До 00:14 отчёт не строится.');

        $this->runCommand('2026-12-19 00:15:00');
        $this->assertSame(1, ScheduledReportRun::query()->where('status', 'ok')->count(), 'Планировщик приходит каждые пять минут: отчёт на 00:14 строится в 00:15, а не в 01:00.');
        $this->assertSame('2026-12-19 00:15:00', $report->refresh()->last_run_at->format('Y-m-d H:i:s'));

        $this->runCommand('2026-12-19 00:20:00');
        $this->assertSame(1, ScheduledReportRun::query()->count(), 'Повторный приход планировщика ничего не строит.');
    }

    public function test_a_failed_attempt_is_not_repeated_on_every_five_minute_visit(): void
    {
        $this->useTool(fn (): array => ScriptedPivotTool::outage());
        $this->report($this->userWithRole('marketer'), ['frequency' => 'daily', 'run_time' => '08:00', 'last_run_at' => '2026-12-17 08:00:00']);

        foreach (['08:00', '08:05', '08:10', '08:30', '08:50'] as $time) {
            $this->runCommand('2026-12-18 '.$time.':00');
        }

        $this->assertSame(1, ScheduledReportRun::query()->where('status', 'unverified')->count(), 'Источник за пять минут не оживает: до 08:55 повтор не нужен.');

        $this->runCommand('2026-12-18 09:00:00');
        $this->assertSame(2, ScheduledReportRun::query()->where('status', 'unverified')->count(), 'Через час после сбоя — повтор.');
    }

    // ---------------------------------------------------------------- колокольчик

    public function test_a_scheduled_run_is_announced_on_the_bell_and_a_button_run_is_not(): void
    {
        $this->useTool(fn (): array => ScriptedPivotTool::byCategory());
        $owner = $this->userWithRole('marketer');
        $report = $this->report($owner, ['frequency' => 'daily', 'run_time' => '08:00', 'last_run_at' => '2026-12-17 08:00:00']);

        $byButton = $this->app->make(ReportRunner::class)->run($report, Carbon::parse('2026-12-17 12:00:00'));
        $this->assertFalse($byButton->refresh()->notify, 'Кнопку «выполнить сейчас» человек нажал сам: результат перед глазами.');
        $this->assertSame(0, Notices::unreadCountFor($owner));

        $this->runCommand('2026-12-18 08:05:00');

        $notice = ScheduledReportRun::query()->where('notify', true)->sole();
        $this->assertSame('ok', $notice->status);
        $this->assertNull($notice->read_at);
        $this->assertSame(1, Notices::unreadCountFor($owner), 'Готовый отчёт по расписанию — на колокольчике.');
        $this->assertSame(0, Notices::unreadCountFor($this->userWithRole('marketer')), 'Чужие отчёты чужой колокольчик не считает.');
    }

    public function test_an_empty_report_is_announced_too_because_emptiness_is_an_answer(): void
    {
        $this->useTool(fn (): array => ScriptedPivotTool::byCategory([]));
        $owner = $this->userWithRole('marketer');
        $this->report($owner, ['frequency' => 'daily', 'run_time' => '08:00', 'last_run_at' => '2026-12-17 08:00:00']);

        $this->runCommand('2026-12-18 08:05:00');

        $this->assertSame(['empty'], ScheduledReportRun::query()->where('notify', true)->pluck('status')->all());
    }

    public function test_a_report_that_is_only_mailed_does_not_ring_the_bell(): void
    {
        $this->useTool(fn (): array => ScriptedPivotTool::byCategory());
        $owner = $this->userWithRole('marketer');
        $this->report($owner, ['frequency' => 'daily', 'run_time' => '08:00', 'last_run_at' => '2026-12-17 08:00:00', 'channels' => ['mail']]);

        $this->runCommand('2026-12-18 08:05:00');

        $this->assertSame(1, ScheduledReportRun::query()->where('status', 'ok')->count());
        $this->assertSame(0, ScheduledReportRun::query()->where('notify', true)->count(), 'Канала «в приложении» нет — и на колокольчике ничего.');
    }

    public function test_a_failed_report_is_announced_once_per_slot_not_on_every_attempt(): void
    {
        $this->useTool(fn (): array => ScriptedPivotTool::outage());
        $owner = $this->userWithRole('marketer');
        $this->report($owner, ['frequency' => 'daily', 'run_time' => '08:00', 'last_run_at' => '2026-12-17 08:00:00']);

        foreach (['08:05', '09:05', '10:05'] as $time) {
            $this->runCommand('2026-12-18 '.$time.':00');
        }

        $this->assertSame(3, ScheduledReportRun::query()->where('status', 'unverified')->count());
        $this->assertSame(1, ScheduledReportRun::query()->where('notify', true)->count(), 'Три попытки — одно уведомление о сбое.');
    }

    public function test_opening_the_report_marks_its_notices_read(): void
    {
        $this->useTool(fn (): array => ScriptedPivotTool::byCategory());
        $owner = $this->userWithRole('marketer');
        $report = $this->report($owner, ['frequency' => 'daily', 'run_time' => '08:00', 'last_run_at' => '2026-12-17 08:00:00']);
        $this->runCommand('2026-12-18 08:05:00');
        $this->assertSame(1, Notices::unreadCountFor($owner));

        $this->actingAs($owner)->get(route('alerts.reports.show', $report))->assertOk();

        $this->assertSame(0, Notices::unreadCountFor($owner));
        $this->assertNotNull(ScheduledReportRun::query()->where('notify', true)->sole()->read_at);
    }

    public function test_a_report_mail_that_only_went_to_the_log_is_not_called_sent(): void
    {
        config(['mail.default' => 'log']);
        $this->useTool(fn (): array => ScriptedPivotTool::byCategory());
        $report = $this->report($this->userWithRole('marketer'), ['channels' => ['in_app', 'mail']]);

        $run = $this->app->make(ReportRunner::class)->run($report)->refresh();

        Mail::assertSent(ScheduledReportMail::class, 1);
        $this->assertNull($run->mail_sent_at);
        $this->assertSame(MailDelivery::NOT_CONFIGURED, $run->mail_error);
    }
}
