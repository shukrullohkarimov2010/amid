<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Evaluation\EvalWarehouse;
use App\Services\Evaluation\HoldoutStore;
use App\Services\Evaluation\ReferenceCalculator;
use App\Services\Evaluation\ScenarioGenerator;
use App\Services\Evaluation\SchemaProfile;
use App\Services\Evaluation\UserDirectory;
use Illuminate\Console\Command;
use Throwable;

/**
 * Заморозить holdout: сгенерировать набор, отделить сценарии с хэшем в holdout и сохранить их вне git.
 *
 * Печатает только SHA-256 манифеста и счётчики по классам — тексты вопросов holdout нигде не выводятся.
 */
final class EvaluateFreezeHoldout extends Command
{
    protected $signature = 'eval:freeze-holdout
        {--seed=eval-2026 : seed генератора}
        {--force : заменить уже замороженный holdout (меняет хэш)}';

    protected $description = 'Заморозить holdout оценки (тексты в storage/app/eval/holdout, наружу — только хэш манифеста)';

    public function handle(): int
    {
        config(['cache.default' => 'array']);

        try {
            $directory = new UserDirectory;
            $warehouse = EvalWarehouse::fromConfig();
            $profile = SchemaProfile::capture($warehouse);
            $seed = (string) $this->option('seed');
            $directory->ensureScopeFixtures($profile, $seed);
            $generator = new ScenarioGenerator($profile, new ReferenceCalculator($warehouse), $seed, $directory->rolesForGenerator());
            $all = $generator->generate();
            $holdout = HoldoutStore::split($all)['holdout'];
            $data = sha1(json_encode([$profile->firstDay, $profile->lastDay, array_map(static fn (array $t): int => $t['rows'], $profile->tables)], JSON_UNESCAPED_UNICODE));
            $frozen = HoldoutStore::default()->freeze($holdout, [
                'seed' => $seed,
                'generator_version' => ScenarioGenerator::VERSION,
                'data_fingerprint' => $data,
            ], (bool) $this->option('force'));
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Holdout заморожен.');
        $this->line('manifest_sha256: '.$frozen['manifest_sha256']);
        $this->line('scenarios_sha256: '.$frozen['scenarios_sha256']);
        $this->line('сценариев в holdout: '.$frozen['count'].' из '.count($all).' ('.round(100 * $frozen['count'] / max(1, count($all)), 1).'%)');
        $this->line('seed: '.$seed.'; версия генератора: '.ScenarioGenerator::VERSION.'; отпечаток данных: '.$data);

        foreach ($frozen['by_class'] as $class => $count) {
            $this->line(sprintf('  %-20s %d', $class, $count));
        }

        return self::SUCCESS;
    }
}
