<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Contracts\LLMDriver;
use App\Services\Agent\AgentService;
use App\Services\Data\ClickHouseService;
use App\Services\Evaluation\CountingLlmDriver;
use App\Services\Evaluation\EvalRunner;
use App\Services\Evaluation\EvalWarehouse;
use App\Services\Evaluation\HoldoutStore;
use App\Services\Evaluation\Judge;
use App\Services\Evaluation\Metrics;
use App\Services\Evaluation\NoLlmDriver;
use App\Services\Evaluation\ReferenceCalculator;
use App\Services\Evaluation\Scenario;
use App\Services\Evaluation\ScenarioGenerator;
use App\Services\Evaluation\SchemaProfile;
use App\Services\Evaluation\TurnRunner;
use App\Services\Evaluation\UserDirectory;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Повторно запускаемая оценка качества чата одной командой.
 *
 *   . scripts/qa_env.sh && php artisan eval:run --set=working --level=plan
 *
 * Сценарии строятся из фактической схемы витрины (SchemaProfile), эталон каждого шага считается собственным
 * SQL оценки (ReferenceCalculator), уровень plan не обращается к модели (платных вызовов нет), уровень full
 * идёт сквозь живую модель малой выборкой по классам и с предохранителем числа вызовов.
 */
final class EvaluateRun extends Command
{
    protected $signature = 'eval:run
        {--set=working : working | holdout | all}
        {--level=plan : plan (без модели) | full (живая модель, платно)}
        {--class= : только эти классы через запятую}
        {--limit=0 : не больше N сценариев}
        {--per-class=0 : выборка: не больше N сценариев на класс (для full)}
        {--seed=eval-2026 : seed генератора}
        {--max-llm-calls=80 : предохранитель платных вызовов (full)}
        {--simulate-outage : прогнать только класс source_unavailable при закрытом порту витрины}
        {--refresh : пересобрать набор, не используя кэш}
        {--json : машиночитаемый итог (только агрегаты)}';

    protected $description = 'Оценка качества чата: сценарии из схемы витрины, независимый эталон, уровни plan и full';

    public function handle(): int
    {
        $set = (string) $this->option('set');
        $level = (string) $this->option('level');

        if (! in_array($set, ['working', 'holdout', 'all'], true) || ! in_array($level, ['plan', 'full'], true)) {
            $this->error('--set: working|holdout|all; --level: plan|full.');

            return self::INVALID;
        }

        // Кэш приложения в этом процессе — в памяти: общий файловый кэш рабочего приложения не трогается.
        config(['cache.default' => 'array']);

        try {
            $directory = new UserDirectory;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $warehouse = EvalWarehouse::fromConfig();
        $reference = new ReferenceCalculator($warehouse);
        $seed = (string) $this->option('seed');
        $store = HoldoutStore::default();

        $this->note('Снимаю профиль витрины...');
        $profile = SchemaProfile::capture($warehouse);
        $directory->ensureScopeFixtures($profile, $seed);
        $fingerprint = $this->fingerprint($profile, $seed);

        $working = [];
        $holdout = [];

        if (in_array($set, ['working', 'all'], true)) {
            $working = $this->workingScenarios($profile, $reference, $directory, $seed, $fingerprint);
        }

        if (in_array($set, ['holdout', 'all'], true)) {
            try {
                $holdout = $store->load();
            } catch (Throwable $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $manifest = json_decode((string) file_get_contents($store->directory().'/manifest.json'), true);

            if (($manifest['data_fingerprint'] ?? null) !== $fingerprint['data']) {
                $this->warn('Данные витрины изменились с момента заморозки holdout: эталон holdout посчитан на прежних данных, часть расхождений может быть устареванием, а не дефектом.');
            }
        }

        $simulateOutage = (bool) $this->option('simulate-outage');
        $only = array_filter(array_map('trim', explode(',', (string) $this->option('class'))));
        $filter = function (array $scenarios) use ($only, $simulateOutage): array {
            $scenarios = array_values(array_filter($scenarios, static fn (Scenario $s): bool => $s->class !== 'source_unavailable' || $simulateOutage));

            if ($simulateOutage) {
                $scenarios = array_values(array_filter($scenarios, static fn (Scenario $s): bool => $s->class === 'source_unavailable'));
            }

            if ($only !== []) {
                $scenarios = array_values(array_filter($scenarios, static fn (Scenario $s): bool => in_array($s->class, $only, true)));
            }

            return $scenarios;
        };

        $working = $this->sample($filter($working), $level);
        $holdout = $this->sample($filter($holdout), $level);
        $limit = (int) $this->option('limit');

        if ($limit > 0) {
            $working = array_slice($working, 0, $limit);
            $holdout = array_slice($holdout, 0, $limit);
        }

        [$driver, $counter] = $this->bindDriver($level);

        if ($simulateOutage) {
            config(['services.clickhouse.port' => 59998]);
            app()->forgetInstance(ClickHouseService::class);
        }

        $runner = new EvalRunner(new TurnRunner(app(AgentService::class), $counter), new Judge, $directory);
        $stamp = date('Ymd-His');
        $report = ['generated_at' => date('c'), 'level' => $level, 'data_fingerprint' => $fingerprint, 'generator_version' => ScenarioGenerator::VERSION, 'sets' => []];

        foreach (['working' => $working, 'holdout' => $holdout] as $name => $scenarios) {
            if ($scenarios === []) {
                continue;
            }

            $this->note(sprintf('Прогон набора %s, уровень %s: %d сценариев', $name, $level, count($scenarios)));
            $quiet = $name === 'holdout';
            $results = $runner->run($scenarios, $level, function (int $done, int $total, array $result) use ($quiet): void {
                if ($done % 10 === 0 || $done === $total) {
                    $this->note(sprintf('  %d/%d (%s %s)', $done, $total, $quiet ? 'holdout' : $result['id'], $result['verdict']));
                }
            });

            $summary = Metrics::summarize($results, $level);
            $summary['llm_budget'] = $counter instanceof CountingLlmDriver ? $counter->breakdown() : ['total' => 0];
            $report['sets'][$name] = ['summary' => $summary];
            $directoryPath = $name === 'holdout' ? $store->privateDirectory() : storage_path('app/eval/working');

            if (! is_dir($directoryPath)) {
                mkdir($directoryPath, 0775, true);
            }

            $full = ['summary' => $summary, 'results' => $results, 'data_fingerprint' => $fingerprint, 'level' => $level, 'generated_at' => $report['generated_at']];
            $suffix = $simulateOutage ? '-outage' : '';
            file_put_contents($directoryPath."/results-{$level}{$suffix}-{$stamp}.json", json_encode($full, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            file_put_contents($directoryPath."/latest-{$level}{$suffix}.json", json_encode($full, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            if (! $quiet && ! $this->option('json')) {
                $this->printFailures($results);
            }
        }

        $this->printSummary($report);

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }

        return self::SUCCESS;
    }

    /**
     * @return array{data: string, schema: string}
     */
    private function fingerprint(SchemaProfile $profile, string $seed): array
    {
        $data = sha1(json_encode([$profile->firstDay, $profile->lastDay, array_map(static fn (array $t): int => $t['rows'], $profile->tables)], JSON_UNESCAPED_UNICODE));
        $schema = sha1(json_encode($profile->columns, JSON_UNESCAPED_UNICODE));

        return ['data' => $data, 'schema' => $schema, 'seed' => $seed, 'first_day' => $profile->firstDay, 'last_day' => $profile->lastDay, 'sales_rows' => $profile->tables['sales']['rows'] ?? 0];
    }

    /**
     * Рабочий набор: из кэша по отпечатку данных либо заново из генератора.
     *
     * @param  array<string, mixed>  $fingerprint
     * @return list<Scenario>
     */
    private function workingScenarios(SchemaProfile $profile, ReferenceCalculator $reference, UserDirectory $directory, string $seed, array $fingerprint): array
    {
        $path = storage_path('app/eval/working/scenarios-'.substr(sha1($fingerprint['data'].$fingerprint['schema'].$seed.ScenarioGenerator::VERSION.HoldoutStore::SPLIT_VERSION.json_encode($directory->rolesForGenerator())), 0, 16).'.json');

        if (! $this->option('refresh') && is_file($path)) {
            $this->note('Рабочий набор взят из кэша: '.basename($path));

            return array_map(static fn (array $row): Scenario => Scenario::fromArray($row), json_decode((string) file_get_contents($path), true));
        }

        $this->note('Генерирую сценарии из схемы витрины (эталонные запросы к витрине)...');
        $generator = new ScenarioGenerator($profile, $reference, $seed, $directory->rolesForGenerator());
        $all = $generator->generate();
        $working = HoldoutStore::split($all)['working'];

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }

        file_put_contents($path, json_encode(array_map(static fn (Scenario $s): array => $s->toArray(), $working), JSON_UNESCAPED_UNICODE));

        return $working;
    }

    /**
     * Выборка по классам для дорогого уровня: до N сценариев на класс, разные шаблоны вперёд.
     *
     * @param  list<Scenario>  $scenarios
     * @return list<Scenario>
     */
    private function sample(array $scenarios, string $level): array
    {
        $perClass = (int) $this->option('per-class');

        if ($perClass <= 0) {
            return $scenarios;
        }

        $byClass = [];

        foreach ($scenarios as $scenario) {
            $byClass[$scenario->class][] = $scenario;
        }

        $sample = [];

        foreach ($byClass as $items) {
            usort($items, static fn (Scenario $a, Scenario $b): int => strcmp(sha1($a->id), sha1($b->id)));
            $seen = [];
            $picked = [];

            foreach ($items as $item) {
                if (! isset($seen[$item->template]) && count($picked) < $perClass) {
                    $seen[$item->template] = true;
                    $picked[] = $item;
                }
            }

            $sample = [...$sample, ...$picked];
        }

        return $sample;
    }

    /**
     * Подставить драйвер модели: без модели на plan, считающая обёртка над настоящей на full.
     *
     * @return array{0: LLMDriver, 1: NoLlmDriver|CountingLlmDriver}
     */
    private function bindDriver(string $level): array
    {
        if ($level === 'plan') {
            $driver = new NoLlmDriver;
        } else {
            $driver = new CountingLlmDriver(app(LLMDriver::class), (int) $this->option('max-llm-calls'));
        }

        app()->instance(LLMDriver::class, $driver);
        app()->forgetInstance(AgentService::class);

        return [$driver, $driver];
    }

    /**
     * @param  list<array<string, mixed>>  $results
     */
    private function printFailures(array $results): void
    {
        $failed = array_filter($results, static fn (array $r): bool => in_array($r['verdict'], ['fail', 'partial'], true));
        $this->newLine();
        $this->line('Расхождения рабочего набора ('.count($failed).'):');

        foreach ($failed as $result) {
            foreach ((array) $result['turns'] as $turn) {
                if ($turn['verdict'] === 'pass') {
                    continue;
                }

                $this->line(sprintf('  [%s] %s #%d %s | %s | %s', strtoupper((string) $turn['verdict']), $result['id'], $turn['position'], $result['class'].'/'.$result['template'], mb_substr((string) $turn['question'], 0, 90), implode('; ', array_slice($turn['reasons'], 0, 2))));
            }
        }
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function printSummary(array $report): void
    {
        foreach ($report['sets'] as $name => $set) {
            $summary = $set['summary'];
            $this->newLine();
            $this->info(sprintf('=== %s / %s: сценариев %d, шагов %d, pass %d, partial %d, fail %d ===', $name, $summary['level'], $summary['scenarios'], $summary['turns'], $summary['verdicts']['pass'], $summary['verdicts']['partial'], $summary['verdicts']['fail']));

            foreach ($summary['metrics'] as $metric => $value) {
                if (is_array($value)) {
                    $rate = $value['rate'] === null ? 'н/п' : number_format($value['rate'] * 100, 1).'%';
                    $this->line(sprintf('  %-34s %s (%s)', $metric, $rate, $value['ok'] === null ? 'среднее по '.$value['n'] : $value['ok'].' из '.$value['n']));
                } else {
                    $this->line(sprintf('  %-34s %s', $metric, (string) $value));
                }
            }

            $this->line('  По классам:');

            foreach ($summary['by_class'] as $class => $row) {
                $this->line(sprintf('    %-20s сценариев %3d  pass %3d  partial %3d  fail %3d  балл %s', $class, $row['scenarios'], $row['pass'], $row['partial'], $row['fail'], $row['score'] === null ? 'н/п' : number_format($row['score'] * 100, 1).'%'));
            }
        }
    }

    private function note(string $message): void
    {
        $this->output->writeln('<comment>'.$message.'</comment>', OutputInterface::VERBOSITY_NORMAL);
    }
}
