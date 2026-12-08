<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\UploadedDataset;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UploadedDataset>
 */
final class UploadedDatasetFactory extends Factory
{
    protected $model = UploadedDataset::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'original_name' => $this->faker->word().'.xlsx',
            'extension' => 'xlsx',
            'kind' => 'tabular',
            'status' => 'ready',
            'storage_path' => 'uploads/'.$this->faker->uuid().'.xlsx',
            'size_bytes' => $this->faker->numberBetween(1000, 500000),
            'clickhouse_table' => 'dataset_'.$this->faker->unique()->numberBetween(1, 100000),
            'sheet_name' => 'Sheet1',
            'row_count' => $this->faker->numberBetween(1, 5000),
            'columns' => [
                ['name' => 'name', 'label' => 'name', 'type' => 'string'],
                ['name' => 'amount', 'label' => 'amount', 'type' => 'number'],
            ],
            'is_active' => false,
        ];
    }

    public function document(): static
    {
        return $this->state(fn (): array => [
            'original_name' => $this->faker->word().'.docx',
            'extension' => 'docx',
            'kind' => 'document',
            'clickhouse_table' => null,
            'sheet_name' => null,
            'row_count' => null,
            'columns' => null,
            'rag_category' => 'upload:'.$this->faker->uuid(),
        ]);
    }

    public function active(): static
    {
        return $this->state(fn (): array => ['is_active' => true]);
    }

    public function failed(): static
    {
        return $this->state(fn (): array => [
            'status' => 'failed',
            'error_message' => 'Не удалось разобрать файл.',
        ]);
    }
}
