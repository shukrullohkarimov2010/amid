<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Dashboard;
use App\Models\DashboardShare;
use App\Models\User;
use App\Services\Dashboards\DashboardExporter;
use App\Services\Dashboards\DashboardVersioner;
use Database\Factories\DashboardVersionFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\ScriptedPivotTool;
use Tests\Support\UsesScriptedPivot;
use Tests\TestCase;

/**
 * Выгрузка дашборда в Excel и CSV: числа те же, что на странице, под правами смотрящего.
 */
final class DashboardExportTest extends TestCase
{
    use RefreshDatabase;
    use UsesScriptedPivot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareScriptedPivot();
    }

    protected function tearDown(): void
    {
        $this->releaseScriptedPivot();

        parent::tearDown();
    }

    private function dashboardOf(User $owner, int $widgets = 2): Dashboard
    {
        $versioner = $this->app->make(DashboardVersioner::class);
        $dashboard = $versioner->create($owner, 'Утренняя сводка');

        for ($i = 1; $i <= $widgets; $i++) {
            $versioner->addWidget($dashboard, DashboardVersionFactory::widget('Виджет '.$i), $owner);
        }

        return $dashboard->refresh();
    }

    public function test_the_csv_of_a_widget_carries_numbers_period_and_total_for_additive_measures(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner);

        $response = $this->actingAs($owner)->get(route('dashboards.widgets.export', [$dashboard, 0, 'format' => 'csv']))->assertOk();
        $csv = $response->getContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv, 'Метка порядка байтов: Excel откроет русский текст без мастера импорта.');
        $this->assertStringContainsString('Виджет 1', $csv);
        $this->assertStringContainsString('Период;', $csv);
        $this->assertStringContainsString('Молочка;1000', $csv, 'Число без пробелов-разрядов.');
        $this->assertStringContainsString('Итого;1600', $csv);
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_the_workbook_has_a_summary_and_a_sheet_per_widget_with_real_numbers(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner, 2);

        $response = $this->actingAs($owner)->get(route('dashboards.export', $dashboard))->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        $book = IOFactory::load($path);

        $this->assertSame(3, $book->getSheetCount());
        $this->assertSame('Сводка', $book->getSheet(0)->getTitle());
        $this->assertSame('Виджет 1', $book->getSheet(0)->getCell('B5')->getValue());
        $sheet = $book->getSheet(1);
        $this->assertStringStartsWith('1. ', $sheet->getTitle());
        $this->assertSame('Категория', $sheet->getCell('A4')->getValue());
        $this->assertSame('Молочка', $sheet->getCell('A5')->getValue());
        $this->assertSame(1000.0, (float) $sheet->getCell('B5')->getValue(), 'Число лежит числом, а не строкой.');
        $this->assertTrue(is_numeric($sheet->getCell('B5')->getValue()));
    }

    public function test_a_widget_the_viewer_cannot_see_is_explained_in_the_file_and_not_left_out_or_zeroed(): void
    {
        $this->useTool(static fn (): array => ScriptedPivotTool::failure('category_scope', 'Эта категория вам не открыта.'));
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner, 1);

        $csv = $this->actingAs($owner)->get(route('dashboards.widgets.export', [$dashboard, 0]))->assertOk()->getContent();

        $this->assertStringContainsString('Состояние;', $csv);
        $this->assertStringNotContainsString('Молочка', $csv);
        $this->assertStringNotContainsString('Итого', $csv);
    }

    public function test_the_numbers_are_calculated_under_the_rights_of_the_viewer_not_the_owner(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner, 1);
        $viewer = $this->userWithRole('category-manager', 'Молочка');
        DashboardShare::factory()->create(['dashboard_id' => $dashboard->getKey(), 'user_id' => $viewer->getKey(), 'can_edit' => false]);

        $this->actingAs($viewer)->get(route('dashboards.widgets.export', [$dashboard, 0]))->assertOk();

        $this->assertSame([$viewer->getKey()], array_unique(array_column($this->tool->calls, 'user_id')));
        $this->assertSame(['Молочка'], $this->tool->calls[0]['categories']);
    }

    public function test_a_foreign_dashboard_a_missing_widget_and_a_guest_are_refused(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner, 1);
        $stranger = $this->userWithRole('marketer');

        $this->actingAs($stranger)->get(route('dashboards.export', $dashboard))->assertNotFound();
        $this->actingAs($stranger)->get(route('dashboards.widgets.export', [$dashboard, 0]))->assertNotFound();
        $this->actingAs($owner)->get(route('dashboards.widgets.export', [$dashboard, 9]))->assertNotFound();

        auth()->logout();
        $this->get(route('dashboards.export', $dashboard))->assertRedirect(route('login'));
    }

    public function test_text_that_looks_like_a_formula_is_not_executed_in_the_csv(): void
    {
        $this->useTool(static fn (): array => ScriptedPivotTool::byCategory([['category' => '=HYPERLINK("http://x")', 'revenue' => 5.0]]));
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner, 1);

        $csv = $this->actingAs($owner)->get(route('dashboards.widgets.export', [$dashboard, 0]))->getContent();

        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString(';=HYPERLINK', $csv);
        $this->assertStringNotContainsString("\n=HYPERLINK", $csv);
    }

    public function test_a_total_over_the_whole_selection_says_so_when_fewer_rows_are_shown(): void
    {
        $this->useTool(static fn (): array => ScriptedPivotTool::byCategory(null, ['rows_in_selection' => 40, 'totals' => ['revenue' => 99999.0]]));
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner, 1);

        $csv = $this->actingAs($owner)->get(route('dashboards.widgets.export', [$dashboard, 0]))->getContent();

        $this->assertStringContainsString('"Итого по всей выборке (40 строк, показано 2)";99999', $csv);
    }

    public function test_the_file_matches_the_screen_page_filters_are_applied_and_named_in_it(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner, 1);

        $csv = $this->actingAs($owner)->get(route('dashboards.widgets.export', ['dashboard' => $dashboard, 'index' => 0, 'format' => 'csv', 'period' => 'last_month', 'store' => 'Магазин А']))
            ->assertOk()->getContent();

        $arguments = $this->tool->calls[array_key_last($this->tool->calls)]['arguments'];
        $this->assertSame('last_month', $arguments['period']);
        $this->assertSame('Магазин А', array_column($arguments['filters'], 'value', 'column')['warehouse']);
        $this->assertStringContainsString('Фильтры страницы — период: прошлый месяц; магазин: Магазин А', $csv);

        $this->actingAs($owner)->get(route('dashboards.widgets.export', ['dashboard' => $dashboard, 'index' => 0, 'format' => 'csv', 'period' => 'next_decade']))->assertStatus(422);
    }

    public function test_the_buttons_are_on_the_dashboard_page(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner, 1);

        $this->actingAs($owner)->get(route('dashboards.show', $dashboard))->assertOk()
            ->assertSee('Скачать в Excel')
            ->assertSee(e(route('dashboards.widgets.export', ['dashboard' => $dashboard, 'index' => 0, 'format' => 'csv', 'version' => 2])), false);
    }

    public function test_the_exporter_keeps_the_header_even_when_there_are_no_rows(): void
    {
        $this->useTool(static fn (): array => ScriptedPivotTool::byCategory([]));
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner, 1);
        $table = $this->app->make(DashboardExporter::class)->table($this->app->make(DashboardVersioner::class)->currentWidgets($dashboard)[0], $owner);

        $this->assertSame('empty', $table['state']);
        $this->assertSame([], $table['rows']);
        $this->assertNotSame([], $table['columns']);
    }
}
