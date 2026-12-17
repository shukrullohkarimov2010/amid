<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\UploadedDataset;
use App\Models\User;
use App\Services\Data\ClickHouseService;
use App\Services\Uploads\DatasetIngestRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeClickHouseWarehouse;
use Tests\TestCase;

/**
 * Удаление загруженного файла из окна «Источник данных».
 *
 * Таблицу файла убирает консольный процесс: запись в ClickHouse из веб-запроса запрещена, и прежнее удаление
 * через очередь с драйвером sync упиралось в этот запрет — файл не удалялся, а пользователь не видел ни слова.
 */
class UploadedDatasetDeleteTest extends TestCase
{
    use RefreshDatabase;

    private FakeClickHouseWarehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake((string) config('uploads.disk'));
        $this->warehouse = new FakeClickHouseWarehouse;
        $this->app->instance(ClickHouseService::class, $this->warehouse);
    }

    /** Вместо консольного процесса — то, что делает команда uploads:drop-table (или отказ витрины). */
    private function runner(bool $dropSucceeds): void
    {
        $this->app->instance(DatasetIngestRunner::class, new class($dropSucceeds) extends DatasetIngestRunner
        {
            public function __construct(private readonly bool $succeeds) {}

            public function dropTable(string $table): bool
            {
                if (! $this->succeeds) {
                    return false;
                }

                app(ClickHouseService::class)->command("DROP TABLE IF EXISTS analytics.{$table}");

                return true;
            }
        });
    }

    private function dataset(User $user, string $table = 'dataset_7'): UploadedDataset
    {
        $this->warehouse->tables[$table] = [['a' => 1]];

        return UploadedDataset::factory()->create(['user_id' => $user->id, 'clickhouse_table' => $table, 'status' => 'ready']);
    }

    public function test_deleting_a_file_drops_its_table_and_removes_the_record(): void
    {
        $this->runner(true);
        $user = User::factory()->create();
        $dataset = $this->dataset($user);

        $this->actingAs($user)->deleteJson(route('chat.datasets.destroy', $dataset->id))
            ->assertOk()
            ->assertJson(['deleted' => true]);

        $this->assertModelMissing($dataset);
        $this->assertArrayNotHasKey('dataset_7', $this->warehouse->tables);
    }

    public function test_when_the_table_cannot_be_dropped_the_file_stays_and_the_user_is_told(): void
    {
        $this->runner(false);
        $user = User::factory()->create();
        $dataset = $this->dataset($user);

        $this->actingAs($user)->deleteJson(route('chat.datasets.destroy', $dataset->id))
            ->assertStatus(503)
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'попробуйте ещё раз'));

        $this->assertModelExists($dataset);
        $this->assertArrayHasKey('dataset_7', $this->warehouse->tables);
    }

    public function test_someone_elses_file_is_not_found_and_nothing_is_dropped(): void
    {
        $this->runner(true);
        $owner = User::factory()->create();
        $dataset = $this->dataset($owner);

        $this->actingAs(User::factory()->create())->deleteJson(route('chat.datasets.destroy', $dataset->id))->assertNotFound();

        $this->assertModelExists($dataset);
        $this->assertArrayHasKey('dataset_7', $this->warehouse->tables);
    }

    public function test_the_console_command_drops_only_an_uploaded_table(): void
    {
        $this->warehouse->tables = ['dataset_7' => [['a' => 1]], 'sales' => [['a' => 1]]];

        $this->artisan('uploads:drop-table', ['table' => 'dataset_7'])->assertSuccessful();
        $this->assertArrayNotHasKey('dataset_7', $this->warehouse->tables);

        foreach (['sales', 'dataset_7; DROP TABLE sales', 'dataset_', '../dataset_1'] as $name) {
            $this->artisan('uploads:drop-table', ['table' => $name])->assertFailed();
        }

        $this->assertArrayHasKey('sales', $this->warehouse->tables);
        $this->assertCount(1, $this->warehouse->commands);
    }
}
