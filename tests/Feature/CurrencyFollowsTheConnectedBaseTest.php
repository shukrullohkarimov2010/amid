<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\ToolCall;
use App\DTO\ToolCallDefinition;
use App\Models\OneCSetting;
use App\Models\UploadedDataset;
use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Charts\WidgetBuilder;
use App\Services\Data\ClickHouseService;
use App\Services\Tools\BaseTool;
use App\Services\Tools\DatasetQueryTool;
use App\Support\Currency;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Валюта и названия зависят от базы, которая подключена последней.
 *
 * Знак рубля стоял в коде: клиент дописывал «₽» к любым деньгам. У базы
 * в сомони или долларах это враньё, у файла, не назвавшего валюту, — тоже.
 * Теперь валюта приходит из источника: из настройки подключённой базы 1С
 * или из шапки столбца загруженного файла. Не названа — знака нет.
 */
class CurrencyFollowsTheConnectedBaseTest extends TestCase
{
    use RefreshDatabase;

    private function connectBase(?string $currency): OneCSetting
    {
        OneCSetting::query()->where('is_active', true)->update(['is_active' => false]);
        Currency::forget();

        return OneCSetting::query()->create([
            'base_url' => 'https://one-c.test/hs/exchange',
            'odata_url' => 'https://one-c.test/odata/standard.odata',
            'username' => 'exchange',
            'password' => 'secret',
            'test_path' => '/ping',
            'test_method' => 'GET',
            'verify_ssl' => true,
            'currency' => $currency,
            'is_active' => true,
        ]);
    }

    /** @return array<string, string|null> */
    public static function headers(): array
    {
        return [
            'рубли' => ['Розничная цена, руб', 'RUB'],
            'знак рубля' => ['Сумма ₽', 'RUB'],
            'сомони' => ['Цена, сомони', 'TJS'],
            'доллары' => ['Выручка, $', 'USD'],
            'доллары словом' => ['Выручка (долл.)', 'USD'],
            'евро' => ['Стоимость, EUR', 'EUR'],
            'тенге' => ['Цена, тенге', 'KZT'],
            'сум' => ['Цена, сум', 'UZS'],
            'сом' => ['Цена, сом', 'KGS'],
            'белорусский рубль' => ['Цена, бел. руб', 'BYN'],
            'количество молчит' => ['Количество', null],
            'артикул молчит' => ['Артикул', null],
            'наименование молчит' => ['Наименование товара', null],
        ];
    }

    #[DataProvider('headers')]
    public function test_the_currency_is_read_from_the_column_header(string $header, ?string $code): void
    {
        $this->assertSame($code, Currency::detect($header));
    }

    public function test_a_code_in_text_becomes_the_sign_of_that_currency(): void
    {
        $this->assertSame('выручка 120 ₽ и 50 сомони и 7 $', Currency::symbolize('выручка 120 RUB и 50 TJS и 7 USD'));
    }

    /** Пока валюта не выбрана — её нет: рубль, которого никто не выбирал, не приписывается. */
    public function test_without_settings_there_is_no_currency(): void
    {
        $this->assertNull(Currency::connected());
        $this->assertNull(Currency::connectedSymbol());
    }

    public function test_a_connection_saved_without_a_currency_has_none(): void
    {
        OneCSetting::query()->create([
            'base_url' => 'https://one-c.test/hs/exchange', 'odata_url' => 'https://one-c.test/odata/standard.odata',
            'username' => 'exchange', 'password' => 'secret', 'test_path' => '/ping', 'test_method' => 'GET',
            'verify_ssl' => true, 'is_active' => true,
        ]);
        Currency::forget();

        $this->assertNull(Currency::connected(), 'Подключению без выбранной валюты приписали рубль.');
    }

    /** Прямое подключение к базе (MySQL) — та же запись настроек, и то же правило. */
    public function test_a_direct_database_connection_follows_the_same_rule(): void
    {
        $setting = $this->connectBase(null);
        $setting->update(['mysql_host' => 'db.test', 'mysql_database' => 'trade']);
        Currency::forget();

        $this->assertTrue($setting->fresh()->hasMysqlConnection());
        $this->assertNull(Currency::connected());

        $setting->update(['currency' => 'TJS']);
        Currency::forget();

        $this->assertSame('сомони', Currency::connectedSymbol());
    }

    public function test_a_base_without_a_currency_reports_no_unit_and_shows_no_sign(): void
    {
        $this->connectBase(null);

        $this->assertSame('', app(AnalyticsSchema::class)->measure(AnalyticsSchema::TABLE_SALES, 'revenue')['unit']);
        $this->assertSame('', app(AnalyticsSchema::class)->table(AnalyticsSchema::TABLE_SALES)['measures']['revenue']['unit'], 'Словарь данных отдал валюту, которой нет.');

        $panel = (new WidgetBuilder)->build([new ToolCall(id: '1', name: 'run_pivot_query', arguments: [], result: ['success' => true, 'data' => ['rows' => $this->salesRows()]])]);

        $this->assertNotSame([], $panel);
        $this->assertSame([null], array_values(array_unique(array_column($panel, 'currency'))), 'Виджеты базы без валюты получили знак.');
    }

    /** Тексты выводов писались для рубля; у базы без валюты знак и пробел перед ним уходят. */
    public function test_rubles_in_tool_texts_disappear_when_the_base_has_no_currency(): void
    {
        $this->connectBase(null);

        $this->assertSame('Средний чек 3 904,7, медиана 2 682.', Currency::localize('Средний чек 3 904,7 ₽, медиана 2 682 ₽.'));
        $this->assertSame(
            ['conclusion' => 'Выручка 120', 'rows' => [['note' => 'разница 15']], 'count' => 4],
            Currency::localize(['conclusion' => 'Выручка 120 ₽', 'rows' => [['note' => 'разница 15 ₽']], 'count' => 4]),
        );
    }

    public function test_rubles_in_tool_texts_become_the_currency_of_the_base(): void
    {
        $this->connectBase('TJS');

        $this->assertSame('Выручка 120 сомони', Currency::localize('Выручка 120 ₽'));

        $this->connectBase('RUB');

        $this->assertSame('Выручка 120 ₽', Currency::localize('Выручка 120 ₽'));
    }

    /** Подпись из шапки файла — со своей валютой; заменять её валютой базы нельзя. */
    public function test_a_file_header_keeps_its_own_sign(): void
    {
        $this->connectBase('TJS');
        [, $result] = $this->fileAnswer('Цена, ₽');

        $this->assertSame('Цена, ₽ (среднее)', $result['data']['field_labels']['avg_cena_0']);
        $this->assertSame('RUB', $result['data']['currency']);
    }

    public function test_a_real_tool_text_follows_the_base(): void
    {
        $tool = new class extends BaseTool
        {
            public function definition(): ToolCallDefinition
            {
                return new ToolCallDefinition(name: 'probe', description: 'probe', inputSchema: ['type' => 'object', 'properties' => new stdClass]);
            }

            public function execute(array $arguments, ?User $user = null): array
            {
                return $this->success(['conclusion' => 'Стоимость запаса 5 000 ₽']);
            }
        };

        $this->connectBase(null);
        $this->assertSame('Стоимость запаса 5 000', $tool->execute([])['data']['conclusion']);

        $this->connectBase('USD');
        $this->assertSame('Стоимость запаса 5 000 $', $tool->execute([])['data']['conclusion']);
    }

    public function test_the_admin_can_choose_no_currency(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin'));
        $this->connectBase('TJS');

        $this->actingAs($admin)->put(route('one-c.update'), $this->payload(['currency' => '']))->assertSessionHasNoErrors();

        Currency::forget();

        $this->assertNull(OneCSetting::getActive()?->currency);
        $this->assertNull(Currency::connectedSymbol());
    }

    public function test_the_last_connected_base_decides(): void
    {
        $this->connectBase('TJS');
        $this->assertSame('сомони', Currency::connectedSymbol());

        $this->connectBase('USD');
        $this->assertSame('$', Currency::connectedSymbol());
    }

    public function test_the_schema_reports_the_currency_of_the_connected_base(): void
    {
        $this->connectBase('TJS');

        $this->assertSame('TJS', app(AnalyticsSchema::class)->measure(AnalyticsSchema::TABLE_SALES, 'revenue')['unit']);

        $this->connectBase('RUB');

        $this->assertSame('RUB', app(AnalyticsSchema::class)->measure(AnalyticsSchema::TABLE_SALES, 'revenue')['unit']);
    }

    /** @return list<array<string, mixed>> */
    private function salesRows(): array
    {
        return [
            ['category' => 'A', 'revenue' => 10.0],
            ['category' => 'B', 'revenue' => 20.0],
            ['category' => 'C', 'revenue' => 15.0],
        ];
    }

    public function test_widgets_of_the_mart_carry_the_currency_of_the_base(): void
    {
        $this->connectBase('TJS');

        $panel = (new WidgetBuilder)->build([new ToolCall(id: '1', name: 'run_pivot_query', arguments: [], result: ['success' => true, 'data' => ['rows' => $this->salesRows()]])]);

        $this->assertNotSame([], $panel);
        $this->assertSame(['сомони'], array_values(array_unique(array_column($panel, 'currency'))));
    }

    public function test_the_ruble_is_not_assumed_when_the_base_says_otherwise(): void
    {
        $this->connectBase('USD');

        $panel = (new WidgetBuilder)->build([new ToolCall(id: '1', name: 'run_pivot_query', arguments: [], result: ['success' => true, 'data' => ['rows' => $this->salesRows()]])]);

        $this->assertNotContains('₽', array_column($panel, 'currency'));
        $this->assertSame(['$'], array_values(array_unique(array_column($panel, 'currency'))));
    }

    public function test_a_tool_that_names_its_own_currency_wins_over_the_base_setting(): void
    {
        $this->connectBase('RUB');

        $panel = (new WidgetBuilder)->build([new ToolCall(id: '1', name: 'tool', arguments: [], result: ['success' => true, 'data' => ['currency' => 'TJS', 'rows' => $this->salesRows()]])]);

        $this->assertSame(['сомони'], array_values(array_unique(array_column($panel, 'currency'))));
    }

    /** @return array{0: User, 1: array<string, mixed>} */
    private function fileAnswer(string $priceLabel): array
    {
        $user = User::factory()->create();
        UploadedDataset::factory()->active()->create([
            'user_id' => $user->id,
            'clickhouse_table' => 'dataset_money',
            'columns' => [
                ['name' => 'tovar', 'label' => 'Товар', 'type' => 'string'],
                ['name' => 'cena', 'label' => $priceLabel, 'type' => 'number'],
                ['name' => 'kolichestvo', 'label' => 'Количество', 'type' => 'number'],
            ],
        ]);

        $rows = array_map(static fn (int $i): array => ['tovar' => 'Товар '.$i, 'avg_cena_0' => 100 + $i * 10, 'sum_kolichestvo_1' => 5 + $i], range(1, 8));

        $this->app->instance(ClickHouseService::class, new class($rows) extends ClickHouseService
        {
            /** @param  list<array<string, mixed>>  $rows */
            public function __construct(private readonly array $rows) {}

            public function readQuery(string $query): array
            {
                return str_contains($query, 'GROUP BY') ? $this->rows : [['avg_cena_0' => 140.0, 'sum_kolichestvo_1' => 60.0]];
            }
        });

        return [$user, app(DatasetQueryTool::class)->execute([
            'measures' => [['agg' => 'avg', 'column' => 'cena'], ['agg' => 'sum', 'column' => 'kolichestvo']],
            'dimensions' => ['tovar'],
        ], $user)];
    }

    public function test_a_file_in_somoni_is_shown_in_somoni_and_only_the_price_is_money(): void
    {
        $this->connectBase('RUB');
        [, $result] = $this->fileAnswer('Цена, сомони');

        $this->assertSame('TJS', $result['data']['currency']);
        $this->assertSame(['avg_cena_0'], $result['data']['money_fields']);

        $panel = (new WidgetBuilder)->build([new ToolCall(id: '1', name: 'query_uploaded_file', arguments: [], result: $result)]);
        $chart = array_values(array_filter($panel, static fn (array $widget): bool => isset($widget['datasets'])));

        $this->assertSame(['сомони'], array_values(array_unique(array_column($panel, 'currency'))), 'Файл в сомони получил рубли базы.');

        $units = [];

        foreach ($chart as $widget) {
            foreach ($widget['datasets'] as $dataset) {
                $units[$dataset['label']] = $dataset['unit'];
            }
        }

        $this->assertSame('money', $units['avg_cena_0']);
        $this->assertSame('count', $units['sum_kolichestvo_1'], 'Количество не деньги, даже если рядом цена.');
    }

    public function test_a_file_that_names_no_currency_gets_no_sign_at_all(): void
    {
        $this->connectBase('RUB');
        [, $result] = $this->fileAnswer('Цена');

        $this->assertNull($result['data']['currency']);
        $this->assertSame([], $result['data']['money_fields']);

        $panel = (new WidgetBuilder)->build([new ToolCall(id: '1', name: 'query_uploaded_file', arguments: [], result: $result)]);

        $this->assertNotSame([], $panel);
        $this->assertSame([null], array_values(array_unique(array_column($panel, 'currency'))), 'Файлу, не назвавшему валюту, приписали рубль базы.');
    }

    public function test_the_admin_can_choose_the_currency_of_the_base(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin'));
        $this->connectBase('RUB');

        $this->actingAs($admin)
            ->put(route('one-c.update'), $this->payload(['currency' => 'TJS']))
            ->assertSessionHasNoErrors();

        Currency::forget();

        $this->assertSame('TJS', OneCSetting::getActive()?->currency);
        $this->assertSame('сомони', Currency::connectedSymbol());
    }

    public function test_an_unknown_currency_is_rejected(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin'));
        $this->connectBase('RUB');

        $this->actingAs($admin)
            ->put(route('one-c.update'), $this->payload(['currency' => 'XXX']))
            ->assertSessionHasErrors('currency');
    }

    public function test_saving_another_setting_does_not_reset_the_currency(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin'));
        $this->connectBase('TJS');

        $this->actingAs($admin)->put(route('one-c.update'), $this->payload())->assertSessionHasNoErrors();

        $this->assertSame('TJS', OneCSetting::getActive()?->currency, 'Сохранение соседней настройки вернуло рубль.');
    }

    public function test_the_settings_page_offers_the_currencies(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin'));
        $this->connectBase('TJS');

        $this->actingAs($admin)
            ->get(route('one-c.edit'))
            ->assertOk()
            ->assertSee('Валюта базы')
            ->assertSee('Таджикский сомони')
            ->assertSee('<option value="TJS" selected', false);
    }

    public function test_the_settings_page_defaults_to_no_currency(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin'));
        $this->connectBase(null);

        $this->actingAs($admin)
            ->get(route('one-c.edit'))
            ->assertOk()
            ->assertSee('<option value="" selected', false)
            ->assertSee('Без валюты');
    }

    /** @param  array<string, mixed>  $overrides */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'base_url' => 'https://one-c.test/hs/exchange',
            'username' => 'exchange',
            'password' => 'secret',
            'test_path' => '/ping',
            'test_method' => 'GET',
            'verify_ssl' => '1',
            'ca_bundle_path' => '',
            'odata_url' => 'https://one-c.test/odata/standard.odata',
        ], $overrides);
    }
}
