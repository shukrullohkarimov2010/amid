<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\OneCUnavailableException;
use App\Models\Department;
use App\Services\Data\OneCService;
use Illuminate\Console\Command;

final class SyncDepartmentsFrom1C extends Command
{
    protected $signature = 'one-c:sync-departments';

    protected $description = 'Synchronize departments from 1C OData';

    public function handle(OneCService $oneC): int
    {
        try {
            $synced = 0;

            foreach ($oneC->getDepartments() as $department) {
                $externalId = $department['Ref_Key'] ?? $department['id'] ?? null;
                $name = $department['Description'] ?? $department['name'] ?? null;

                if (! is_string($externalId) || ! is_string($name) || $name === '') {
                    continue;
                }

                Department::query()->updateOrCreate(
                    ['external_1c_id' => $externalId],
                    ['name' => $name, 'is_active' => true],
                );
                $synced++;
            }

            $this->info("Synchronized {$synced} departments.");

            return self::SUCCESS;
        } catch (OneCUnavailableException $exception) {
            report($exception);
            $this->error('1C is unavailable; no departments were synchronized.');

            return self::FAILURE;
        }
    }
}
