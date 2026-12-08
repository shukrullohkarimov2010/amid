<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\IngestUploadedDatasetJob;
use App\Models\UploadedDataset;
use App\Models\User;
use App\Services\Data\ClickHouseService;
use App\Services\Uploads\ActiveSourceResolver;
use App\Services\Uploads\DatasetIngestRunner;
use App\Services\Uploads\TabularDatasetIngestor;
use App\Services\Uploads\UploadPurger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\FakeClickHouseWarehouse;
use Tests\TestCase;

/**
 * Жизнь загруженной таблицы: подключил → разобралась сразу → файл не остался → срок вышел → убрана.
 */
class UploadedDatasetLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private FakeClickHouseWarehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake((string) config('uploads.disk'));
        $this->warehouse = new FakeClickHouseWarehouse;
        $this->app->instance(ClickHouseService::class, $this->warehouse);

        // Вместо консольного процесса — тот же разбор тут же, как делает команда uploads:ingest.
        $this->app->instance(DatasetIngestRunner::class, new class extends DatasetIngestRunner
        {
            public function run(UploadedDataset $dataset): void
            {
                try {
                    app(TabularDatasetIngestor::class)->ingest($dataset);
                } catch (\Throwable $exception) {
                    $dataset->update(['status' => 'failed', 'error_message' => $exception->getMessage()]);
                }
            }
        });
    }

    private function user(): User
    {
        return User::factory()->create();
    }

    /** @param  list<string>  $sheetNames */
    private function book(array $sheetNames, ?callable $fill = null): UploadedFile
    {
        $book = new Spreadsheet;

        foreach ($sheetNames as $i => $name) {
            $sheet = $i === 0 ? $book->getActiveSheet() : $book->createSheet();
            $sheet->setTitle($name);
            $fill !== null ? $fill($sheet, $name) : $sheet->fromArray([['Товар', 'Цена'], ['Хлеб', 50], ['Молоко', 90]], null, 'A1');
        }

        $path = tempnam(sys_get_temp_dir(), 'bk').'.xlsx';
        (new Xlsx($book))->save($path);
        $file = UploadedFile::fake()->createWithContent('book.xlsx', (string) file_get_contents($path));
        @unlink($path);

        return $file;
    }

    /** @return list<string> */
    private function storedFiles(): array
    {
        return Storage::disk((string) config('uploads.disk'))->allFiles('uploads');
    }

    public function test_a_csv_is_ready_at_once_and_the_file_is_not_kept(): void
    {
        $response = $this->actingAs($this->user())
            ->postJson('/chat/datasets', ['file' => UploadedFile::fake()->createWithContent('sales.csv', "Товар;Сумма\nА;1\nБ;2\n")])
            ->assertCreated();

        $response->assertJsonPath('dataset.status', 'ready')
            ->assertJsonPath('dataset.row_count', 2)
            ->assertJsonPath('datasets.0.report.rows_loaded', 2);

        $this->assertNotNull($response->json('dataset.expires_at'));
        $this->assertSame([], $this->storedFiles(), 'Исходный файл остался на диске.');
    }

    public function test_every_sheet_of_a_book_becomes_its_own_source(): void
    {
        $response = $this->actingAs($this->user())
            ->postJson('/chat/datasets', ['file' => $this->book(['Товары', 'Магазины'])])
            ->assertCreated();

        $names = array_column($response->json('datasets'), 'original_name');

        $this->assertSame(['book.xlsx · Товары', 'book.xlsx · Магазины'], $names);
        $this->assertSame(['ready', 'ready'], array_column($response->json('datasets'), 'status'));
        $this->assertSame([], $this->storedFiles());
    }

    public function test_an_empty_sheet_among_several_is_not_kept_as_a_broken_source(): void
    {
        $file = $this->book(['Данные', 'Пустой'], function ($sheet, string $name): void {
            if ($name === 'Данные') {
                $sheet->fromArray([['Товар', 'Цена'], ['Хлеб', 50]], null, 'A1');
            }
        });

        $response = $this->actingAs($this->user())->postJson('/chat/datasets', ['file' => $file])->assertCreated();

        $this->assertCount(1, $response->json('datasets'));
        $this->assertSame(1, UploadedDataset::query()->count());
    }

    public function test_a_broken_book_is_reported_with_a_reason_and_leaves_no_file(): void
    {
        $response = $this->actingAs($this->user())
            ->postJson('/chat/datasets', ['file' => UploadedFile::fake()->createWithContent('bad.xlsx', 'это не xlsx')])
            ->assertCreated();

        $response->assertJsonPath('dataset.status', 'failed');
        $this->assertNotEmpty($response->json('dataset.error_message'));
        $this->assertSame([], $this->storedFiles());
    }

    public function test_a_document_still_goes_to_the_queue(): void
    {
        Bus::fake();

        $this->actingAs($this->user())
            ->postJson('/chat/datasets', ['file' => UploadedFile::fake()->createWithContent('rules.docx', 'x')])
            ->assertStatus(202);

        Bus::assertDispatched(IngestUploadedDatasetJob::class);
    }

    public function test_an_expired_table_cannot_answer_or_be_switched_on(): void
    {
        $user = $this->user();
        $fresh = UploadedDataset::factory()->create(['user_id' => $user->id, 'is_active' => true, 'expires_at' => now()->addDay()]);
        $resolver = app(ActiveSourceResolver::class);

        $this->assertSame($fresh->id, $resolver->active($user)?->id);

        $fresh->update(['expires_at' => now()->subMinute()]);

        $this->assertNull($resolver->active($user), 'По просроченной таблице чат продолжал отвечать.');

        $this->expectException(InvalidArgumentException::class);
        $resolver->activate($user, $fresh);
    }

    public function test_purging_removes_expired_tables_and_keeps_fresh_ones(): void
    {
        $user = $this->user();
        $old = UploadedDataset::factory()->create(['user_id' => $user->id, 'clickhouse_table' => 'dataset_old', 'expires_at' => now()->subHour()]);
        $new = UploadedDataset::factory()->create(['user_id' => $user->id, 'clickhouse_table' => 'dataset_new', 'expires_at' => now()->addDays(3)]);
        $this->warehouse->tables = ['dataset_old' => [['a' => 1]], 'dataset_new' => [['a' => 1]]];

        $removed = app(UploadPurger::class)->purgeExpired();

        $this->assertSame(1, $removed);
        $this->assertNull(UploadedDataset::query()->find($old->id));
        $this->assertNotNull(UploadedDataset::query()->find($new->id));
        $this->assertArrayNotHasKey('dataset_old', $this->warehouse->tables);
        $this->assertArrayHasKey('dataset_new', $this->warehouse->tables);
    }

    public function test_a_parse_nobody_is_running_any_more_is_marked_failed(): void
    {
        $user = $this->user();
        $stale = UploadedDataset::factory()->create(['user_id' => $user->id, 'status' => 'processing', 'created_at' => now()->subHour()]);
        $running = UploadedDataset::factory()->create(['user_id' => $user->id, 'status' => 'processing', 'created_at' => now()->subMinute()]);

        $this->assertSame(1, app(UploadPurger::class)->failStale());

        $this->assertSame('failed', $stale->fresh()->status);
        $this->assertStringContainsString('прервался', (string) $stale->fresh()->error_message);
        $this->assertSame('processing', $running->fresh()->status, 'Свежий разбор помечен оборванным.');
    }

    public function test_the_list_shows_the_report_and_the_expiry(): void
    {
        $user = $this->user();
        UploadedDataset::factory()->create([
            'user_id' => $user->id,
            'expires_at' => now()->addDays(7),
            'report' => ['rows_read' => 3, 'rows_loaded' => 2, 'excluded_totals_count' => 1, 'excluded_totals' => [], 'control' => [], 'warnings' => ['внимание'], 'verified' => true, 'internal' => 'скрыто'],
        ]);

        $item = $this->actingAs($user)->getJson('/chat/datasets')->assertOk()->json('datasets.0');

        $this->assertSame(1, $item['report']['excluded_totals_count']);
        $this->assertSame(['внимание'], $item['report']['warnings']);
        $this->assertArrayNotHasKey('internal', $item['report'], 'Служебные поля отчёта не должны уходить в браузер.');
        $this->assertNotNull($item['expires_at']);
    }

    public function test_the_console_command_loads_a_table_and_records_a_failure(): void
    {
        $ok = UploadedDataset::factory()->create(['extension' => 'csv', 'status' => 'processing', 'storage_path' => 'uploads/x/ok.csv', 'clickhouse_table' => null, 'columns' => null, 'row_count' => null]);
        Storage::disk((string) config('uploads.disk'))->put('uploads/x/ok.csv', "Товар;Сумма\nА;1\n");

        $this->artisan('uploads:ingest', ['dataset' => $ok->id])->assertSuccessful();
        $this->assertSame('ready', $ok->fresh()->status);

        $missing = UploadedDataset::factory()->create(['extension' => 'csv', 'status' => 'processing', 'storage_path' => 'uploads/x/gone.csv']);

        $this->artisan('uploads:ingest', ['dataset' => $missing->id])->assertFailed();
        $this->assertSame('failed', $missing->fresh()->status);
        $this->assertNotEmpty($missing->fresh()->error_message);
    }
}
