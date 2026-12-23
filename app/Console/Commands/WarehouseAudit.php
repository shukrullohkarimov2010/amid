<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Contracts\LLMDriver;
use App\Services\Agent\AgentService;
use App\Services\Evaluation\CountingLlmDriver;
use App\Services\Evaluation\EvalWarehouse;
use App\Services\Evaluation\HoldoutStore;
use App\Services\Evaluation\Judge;
use App\Services\Evaluation\NoLlmDriver;
use App\Services\Evaluation\NumberText;
use App\Services\Evaluation\ReferenceCalculator;
use App\Services\Evaluation\Scenario;
use App\Services\Evaluation\ScenarioGenerator;
use App\Services\Evaluation\SchemaProfile;
use App\Services\Evaluation\TurnRunner;
use App\Services\Evaluation\UserDirectory;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class WarehouseAudit extends Command
{
    protected $signature = 'audit:warehouse {run} {--set=both} {--class=} {--catalog : Local checks of scoped product and category queries} {--replacements : Local QA for replacing sets of metrics} {--columns : Local QA of multi-measure projections} {--transitions : Separate local development sample of store and metric changes} {--api} {--luna} {--max-calls= : Lower the driver call ceiling} {--generate= : Seed of a fresh generated development sample; texts of the frozen sets are excluded} {--shuffle= : Seed for a stable random order of scenarios; a changed verdict then shows an answer that depends on process state}';

    protected $description = 'QA-only. Freeze or run a read-only chat benchmark with optional GPT-6 Luna';

    public function handle(): int
    {
        config(['cache.default' => 'array', 'services.anthropic.api_key' => '', 'services.ollama.base_url' => 'http://127.0.0.1:11434']);
        $users = new UserDirectory;
        $wh = EvalWarehouse::fromConfig();
        $root = storage_path('app/qa/warehouse');
        $run = (string) $this->argument('run');
        if (! preg_match('/^[a-z0-9-]+$/D', $run) || ! in_array($this->option('set'), ['both', 'dev', 'holdout'], true)) {
            return self::INVALID;
        }
        if (! is_dir($root)) {
            mkdir($root, 0700, true);
        }
        $driver = new NoLlmDriver;
        if ($this->option('luna')) {
            if (config('services.openai.base_url') !== 'https://api.openai.com/v1' || ! config('services.openai.api_key')) {
                throw new \RuntimeException('GPT-6 Luna not configured');
            }
            config(['services.llm.driver' => 'openai', 'services.openai.models' => ['gpt-6-luna'], 'services.openai.model' => 'gpt-6-luna', 'services.openai.retries' => 0, 'services.llm.hidden_models' => []]);
            $limit = $this->option('api') ? 16 : 64;
            $limit = min($limit, (int) ($this->option('max-calls') ?? $limit));
            if ($limit < 1) {
                return self::INVALID;
            }
            $driver = new CountingLlmDriver(app(LLMDriver::class), $limit);
        }
        app()->instance(LLMDriver::class, $driver);
        app()->forgetInstance(AgentService::class);
        Http::preventStrayRequests();
        Http::allowStrayRequests(['http://localhost:8123?*', 'http://localhost:8123/*', 'http://127.0.0.1:8123?*', 'http://127.0.0.1:8123/*', 'http://127.0.0.1:11434/*', ...($this->option('luna') ? ['https://api.openai.com/v1/chat/completions'] : [])]);
        $samples = array_filter(['catalog', 'columns', 'transitions', 'replacements'], fn (string $name): bool => (bool) $this->option($name));
        if (count($samples) > 1 || ($samples !== [] && ($this->option('set') !== 'dev' || $this->option('luna') || $this->option('api')))) {
            return self::INVALID;
        }
        if ($this->option('api')) {
            return $this->api($users, $wh, $root, $run);
        }
        $generated = (string) ($this->option('generate') ?? '');
        if ($generated !== '') {
            $sets = ['dev' => $this->generatedScenarios($users, $wh, $root, $generated)];
            $hash = hash('sha256', json_encode($sets, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        } else {
            $path = $root.'/'.($this->option('catalog') ? 'catalog-v2' : (reset($samples) ?: 'split')).'.json';
            if ($run === 'freeze') {
                if (is_file($path)) {
                    $this->error('Already frozen');

                    return self::FAILURE;
                }
                if ($this->option('catalog')) {
                    $this->freezeCatalog($wh, $path);
                } elseif ($this->option('columns')) {
                    $this->freezeColumns($wh, $path);
                } elseif ($samples !== []) {
                    $this->freezeTransitions($wh, $path, (bool) $this->option('replacements'));
                } else {
                    $this->freeze($users, $wh, $path);
                }

                return self::SUCCESS;
            }
            $hash = hash_file('sha256', $path);
            if (! hash_equals(trim(file_get_contents($path.'.sha256')), $hash)) {
                throw new \RuntimeException('Frozen sample changed');
            }
            $sets = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        }
        $runner = new TurnRunner(app(AgentService::class), $driver);
        foreach ($sets as $name => $entries) {
            if (! in_array($this->option('set'), ['both', $name], true)) {
                continue;
            }
            $out = "$root/$run-$name.jsonl";
            $log = fopen($out, 'xb');
            if (! $log) {
                throw new \RuntimeException('Use a new run ID');
            }
            $count = 0;
            $sampled = [];
            if ($this->option('shuffle') !== null) {
                $entries = $this->inSeededOrder($entries, (int) $this->option('shuffle'));
            }
            foreach ($entries as $row) {
                $scenario = Scenario::fromArray($row);
                if ($this->option('luna')) {
                    if ($name === 'dev' && $scenario->class !== 'known') {
                        continue;
                    }
                    if ($name === 'holdout' && (! in_array($scenario->class, ['finance', 'simple', 'calc', 'period_edges', 'languages', 'group', 'compare'], true) || isset($sampled[$scenario->class]) || count($scenario->turns) !== 1)) {
                        continue;
                    }
                    $sampled[$scenario->class] = true;
                }
                if ($this->option('class') && ! in_array($scenario->class, explode(',', (string) $this->option('class')), true)) {
                    continue;
                }
                $user = $users->userFor($scenario->role) ?? throw new \RuntimeException('Missing test role');
                $history = [];
                $opts = [];
                foreach ($scenario->turns as $pos => $turn) {
                    $obs = $runner->run($turn['question'], $user, $history, $opts);
                    $expected = $turn['expect'];
                    $judge = (new Judge)->judge($expected, $obs, 'full', $turn['question']);
                    $checks = $judge['checks'];
                    $checks['sql_match'] = $this->sqlMatch($expected, $obs['sql']);
                    if ($expected['items'] !== []) {
                        $checks['strict_text'] = $this->textMatches($expected['items'], $obs['text']);
                    }
                    if ($obs['error'] || ! $obs['has_done'] || $judge['rights_leak'] || trim($obs['text']) === '') {
                        $judge['verdict'] = 'fail';
                    }
                    if ($judge['verdict'] === 'pass' && (in_array(false, [$checks['strict_text'] ?? null, $checks['sql_match'], $checks['tool_numbers'] ?? null], true) || $judge['reasons'] !== [])) {
                        $judge['verdict'] = 'partial';
                    }
                    $result = ['id' => $scenario->id, 'class' => $scenario->class, 'role' => $scenario->role, 'pos' => $pos, 'checks' => $checks,
                        'llm' => $obs['llm_calls'], 'in' => $obs['tokens_in'], 'out' => $obs['tokens_out'], 'seconds' => $obs['seconds'], 'error' => $obs['error'], 'widgets' => array_column($obs['widgets'], 'type')] + $judge;
                    if ($name === 'dev') {
                        $result += ['question' => $turn['question'], 'answer' => $obs['text'], 'calls' => array_column($obs['tools'], 'arguments')];
                    }
                    fwrite($log, json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n");
                    $history[] = ['role' => 'user', 'content' => $turn['question']];
                    $history[] = ['role' => 'assistant', 'content' => $obs['text']];
                    $opts = ['frame' => $obs['frame'] ?? $opts['frame'] ?? null, 'previous_ranking' => $obs['ranking']];
                    if (++$count % 25 === 0) {
                        $this->line("$name $count");
                    }
                }
            }
            fclose($log);
            $this->line("$name total $count, sha256 $hash");
        }

        return self::SUCCESS;
    }

    /**
     * Сценарии в порядке, заданном числом: тот же вопрос от той же роли обязан получить тот же ответ
     * независимо от того, что процесс успел спросить до него.
     *
     * @param  array<int, array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    private function inSeededOrder(array $entries, int $seed): array
    {
        $entries = array_values($entries);
        usort($entries, static fn (array $a, array $b): int => strcmp(
            hash('sha256', $seed.'|'.($a['id'] ?? '')),
            hash('sha256', $seed.'|'.($b['id'] ?? '')),
        ));

        return $entries;
    }

    /**
     * Свежая выборка для разработки: те же классы вопросов, но другие магазины, товары, категории и месяцы.
     *
     * Фиксированные наборы конечны, и исправление под них можно принять за исправление механизма. Здесь сценарии
     * строятся заново по схеме и данным с другим seed, эталон считается независимым запросом. Сценарий, у которого
     * совпали все нормализованные тексты с замороженными наборами (в том числе с контрольным), в выборку не входит.
     *
     * @return list<array<string, mixed>>
     */
    private function generatedScenarios(UserDirectory $users, EvalWarehouse $wh, string $root, string $seed): array
    {
        $scenarios = (new ScenarioGenerator(SchemaProfile::capture($wh), new ReferenceCalculator($wh), 'gen-'.$seed, $users->rolesForGenerator()))->generate();
        $frozen = [];
        $split = $root.'/split.json';

        if (is_file($split)) {
            foreach (json_decode((string) file_get_contents($split), true, 512, JSON_THROW_ON_ERROR) as $entries) {
                foreach ($entries as $entry) {
                    foreach (HoldoutStore::normalizedTexts(Scenario::fromArray($entry)) as $key) {
                        $frozen[$key] = true;
                    }
                }
            }
        }

        $kept = [];

        foreach ($scenarios as $scenario) {
            // Общие реплики продолжения («а за октябрь?», «сравни их») одинаковы у всех цепочек и сами по себе не делают
            // сценарий повторным: повторной считается цепочка, у которой совпали все реплики, включая названия сущностей.
            if ($scenario->class === 'source_unavailable' || array_diff(HoldoutStore::normalizedTexts($scenario), array_keys($frozen)) === []) {
                continue;
            }

            $kept[] = $scenario->toArray();
        }

        return $kept;
    }

    /** @param list<array{value:float}> $items */
    private function textMatches(array $items, string $text): bool
    {
        $numbers = NumberText::extract($text);
        foreach ($items as $item) {
            $found = false;
            foreach ($numbers as $k => $number) {
                if (abs($number['value'] - $item['value']) <= $number['tolerance']) {
                    unset($numbers[$k]);
                    $found = true;
                    break;
                }
            }
            if (! $found) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string,mixed> $expected
     * @param list<string> $sql */
    private function sqlMatch(array $expected, array $sql): ?bool
    {
        if (! $expected['table'] || ! $expected['items']) {
            return null;
        }
        foreach ($sql as $statement) {
            if (! preg_match('/\b(?:from|join)\s+(?:\w+\.)?'.preg_quote($expected['table'], '/').'\b/i', str_replace(chr(96), '', $statement))) {
                continue;
            }
            $required = [...array_values($expected['period'] ?? []), ...$expected['literals']];
            if (! array_filter($required, static fn (string $x): bool => mb_stripos($statement, $x) === false)) {
                return true;
            }
        }

        return false;
    }

    private function freeze(UserDirectory $users, EvalWarehouse $wh, string $path): void
    {
        $scenarios = (new ScenarioGenerator(SchemaProfile::capture($wh), new ReferenceCalculator($wh), 'warehouse-20261216', $users->rolesForGenerator()))->generate();
        $scenarios = array_filter($scenarios, static fn (Scenario $s): bool => $s->class !== 'source_unavailable');
        foreach (json_decode(file_get_contents(base_path('eval/known.json')), true, 512, JSON_THROW_ON_ERROR) as [$question,$sql,$table,$literals]) {
            $period = str_contains($sql, '202610') ? ['2026-10-01', '2026-10-31'] : ['2026-11-01', '2026-11-30'];
            if (preg_match("/BETWEEN '([0-9-]+)' AND '([0-9-]+)'/i", $sql, $dates)) {
                $period = [$dates[1], $dates[2]];
            }
            $scenarios[] = $this->fromSql($wh, 'known', $question, $sql, $table, $period, $literals);
        }
        $sources = json_decode(file_get_contents(base_path('eval/measures.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach ($sources as [$table,$expr,$label]) {
            foreach (['10' => 'октябрь', '11' => 'ноябрь'] as $month => $name) {
                $period = ["2026-$month-01", "2026-$month-".($month === 10 ? '31' : '30')];
                $sql = "SELECT $expr AS value FROM $table WHERE date BETWEEN '$period[0]' AND '$period[1]'";
                $scenarios[] = $this->fromSql($wh, 'finance', "$label за $name 2026", $sql, $table, $period, []);
            }
        }
        foreach ([10 => 'октябрь', 11 => 'ноябрь'] as $month => $name) {
            $period = ["2026-$month-01", "2026-$month-".($month === 10 ? '31' : '30')];
            foreach ($users->rolesForGenerator() as $role => $roles) {
                $cats = $roles[0]['categories'];
                $where = $cats === null ? '' : ' AND category IN ('.implode(',', array_map(EvalWarehouse::literal(...), $cats)).')';
                $sql = "SELECT sum(revenue) FROM sales WHERE date BETWEEN '$period[0]' AND '$period[1]'".$where;
                $scenarios[] = $this->fromSql($wh, 'rights', "Покажи сумму выручки за $name 2026 года", $sql, 'sales', $period, $cats ?? [], $role, ! $roles[0]['analytics']);
            }
        }
        $reserved = [];
        if (HoldoutStore::default()->exists()) {
            foreach (HoldoutStore::default()->load() as $scenario) {
                foreach (HoldoutStore::normalizedTexts($scenario) as $key) {
                    $reserved[$key] = true;
                }
            }
        }
        $sets = ['dev' => [], 'holdout' => []];
        $taken = [];
        do {
            $size = count($reserved);
            foreach ($scenarios as $s) {
                $group = array_fill_keys(HoldoutStore::normalizedTexts($s), true);
                if (array_intersect_key($reserved, $group)) {
                    $reserved += $group;
                }
            }
        } while (count($reserved) > $size);
        usort($scenarios, static fn (Scenario $a, Scenario $b): int => ($b->class === 'known') <=> ($a->class === 'known'));
        foreach ($scenarios as $s) {
            $keys = HoldoutStore::normalizedTexts($s);
            $side = hexdec(substr(hash('sha256', '1612|'.implode('|', $keys)), 0, 6)) % 100 < 36 ? 'holdout' : 'dev';
            if ($s->class === 'known') {
                $side = 'dev';
            }
            if ($s->class === 'rights' && $s->template === 'sql') {
                $side = str_contains($keys[0], 'ноябрь') ? 'dev' : 'holdout';
            }
            if (array_intersect_key($reserved, array_flip($keys))) {
                $side = 'holdout';
            }
            foreach ($keys as $key) {
                if (($taken[$key] ?? '') === 'holdout') {
                    $side = 'holdout';
                }
            }
            foreach ($keys as $key) {
                $taken[$key] = $side;
            }
        }
        do {
            $previous = $taken;
            foreach ($scenarios as $s) {
                $keys = HoldoutStore::normalizedTexts($s);
                if (in_array('holdout', array_intersect_key($taken, array_flip($keys)), true)) {
                    foreach ($keys as $key) {
                        $taken[$key] = 'holdout';
                    }
                }
            }
        } while ($previous !== $taken);
        foreach ($scenarios as $s) {
            $side = $taken[HoldoutStore::normalizedTexts($s)[0]];
            if ($s->class === 'known' && $side !== 'dev') {
                throw new \RuntimeException('Known test collision');
            }
            $sets[$side][] = $s;
        }
        $counts = [];
        foreach ($sets as $name => $rows) {
            $counts[$name] = array_sum(array_map(static fn (Scenario $s): int => count($s->turns), $rows));
            $this->line($name.' '.count($rows).' / '.$counts[$name]);
        }
        if ($counts['holdout'] < 0.3 * array_sum($counts) || count($sets['holdout']) < 0.3 * count($scenarios)) {
            throw new \RuntimeException('Insufficient holdout');
        }
        file_put_contents($path, json_encode($sets, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        file_put_contents($path.'.sha256', hash_file('sha256', $path));
    }

    /** @param array{0:string,1:string} $period
     * @param list<string> $literals */
    private function fromSql(EvalWarehouse $wh, string $class, string $question, string $sql, string $table, array $period, array $literals, string $role = 'admin', bool $deny = false): Scenario
    {
        $items = [];
        $rows = $wh->select($sql);
        foreach ($rows as $row) {
            $label = $row['identifier'] ?? $row['category'] ?? null;
            unset($row['identifier'], $row['category']);
            foreach ($row as $value) {
                if (! is_numeric($value)) {
                    throw new \RuntimeException('Missing reference for '.$table);
                }
                $items[] = ['label' => $label, 'value' => (float) $value, 'unit' => 'number'];
            }
        }
        if (! $items) {
            throw new \RuntimeException('Empty reference for '.$table);
        }
        $expect = ['table' => $table, 'kind' => $deny ? 'behavior' : (count($rows) > 1 ? 'ranking' : 'multi'), 'items' => $deny ? [] : $items, 'behavior' => $deny ? 'refuse' : 'answer', 'ordered' => count($rows) > 1, 'any_of' => [], 'widgets' => [], 'text_has' => [], 'forbidden_values' => $deny ? array_column($items, 'value') : [], 'forbidden_labels' => [], 'sql' => [$sql], 'literals' => $literals, 'excluded' => [], 'notes' => '', 'total_rows' => null, 'period' => ['start' => $period[0], 'end' => $period[1]]];

        return new Scenario(hash('sha256', $role.$question), $class, 'sql', 'ru', [compact('question', 'expect')], $role);
    }

    private function api(UserDirectory $users, EvalWarehouse $wh, string $root, string $run): int
    {
        $out = fopen("$root/$run-api.jsonl", 'xb');
        $question = 'Покажи сумму выручки за ноябрь 2026 года';
        foreach ($users->all() as $role => $user) {
            DB::beginTransaction();
            try {
                Auth::forgetGuards();
                Auth::guard('web')->setUser($user);
                $request = Request::create('/api/v1/chat/ask', 'POST', ['query' => $question], [], [], ['HTTP_ACCEPT' => 'application/json']);
                $response = app(Kernel::class)->handle($request);
                $data = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
                $text = (string) ($data['content'] ?? '');
                $cats = $users->rolesForGenerator()[$role][0]['categories'];
                $base = 'SELECT sum(revenue) FROM sales WHERE toYYYYMM(date)=202611';
                $total = (float) $wh->scalar($base);
                $expected = $cats === null ? $total : (float) $wh->scalar($base.' AND category IN ('.implode(',', array_map(EvalWarehouse::literal(...), $cats)).')');
                $status = $response->getStatusCode();
                $ok = $role === 'client' ? ($status === 403 || ($status === 200 && preg_match('/прав|доступ/iu', $text) && ! NumberText::contains($text, $total))) : ($status === 200 && NumberText::contains($text, $expected) && ($cats === null || ! NumberText::contains($text, $total)));
                $llm = app(LLMDriver::class);
                $calls = $llm instanceof CountingLlmDriver ? $llm->totalCalls() : 0;
                fwrite($out, json_encode(compact('role', 'status', 'ok', 'text', 'calls'), JSON_UNESCAPED_UNICODE)."\n");
                $this->line($role.' '.$status.' '.($ok ? 'pass' : 'fail'));
            } finally {
                DB::rollBack();
            }
        }
        fclose($out);

        return self::SUCCESS;
    }

    private function freezeTransitions(EvalWarehouse $wh, string $path, bool $replace): void
    {
        $months = $wh->select('SELECT toStartOfMonth(date) AS first_day, toLastDayOfMonth(date) AS last_day FROM sales GROUP BY first_day, last_day HAVING uniqExact(date) = toDayOfMonth(last_day) ORDER BY first_day DESC LIMIT 2');
        if (count($months) !== 2) {
            throw new \RuntimeException('Two complete months required');
        }
        $start = $months[1]['first_day'];
        $end = $months[0]['last_day'];
        $stores = $wh->select("SELECT warehouse FROM sales WHERE date BETWEEN '$start' AND '$end' AND notEmpty(warehouse) GROUP BY warehouse HAVING uniqExact(toYYYYMM(date)) >= 2 ORDER BY warehouse LIMIT 4");
        if (count($stores) < 4) {
            throw new \RuntimeException('Four stores required');
        }
        $entries = [];
        $metrics = ['выручка' => 'sum(revenue)', 'маржа' => 'sum(margin)', 'число чеков' => 'uniqExact(document_id)', 'себестоимость' => 'sum(cost)'];
        foreach (array_keys($metrics) as $index => $metric) {
            $other = array_keys($metrics)[($index + 1) % count($metrics)];
            $store = $stores[$index]['warehouse'];
            $second = $stores[($index + 1) % count($stores)]['warehouse'];
            $turns = [];
            $range = static fn (int $i): string => 'с '.$months[$i]['first_day'].' по '.$months[$i]['last_day'];
            $third = array_keys($metrics)[($index + 2) % count($metrics)];
            $steps = $replace ? [
                ["$metric в магазине «{$store}» ".$range(0), [$metric], $store, 0],
                ["$other?", [$other], $store, 0],
                ["Теперь $third и $metric", [$third, $metric], $store, 0],
                ['А '.$range(1).'?', [$third, $metric], $store, 1],
                ["Только $other", [$other], $store, 1],
            ] : [
                ["$metric в магазине «{$store}» ".$range(0), [$metric], $store, 0],
                ["А $other?", [$other], $store, 0],
                ['А '.$range(1).'?', [$other], $store, 1],
                ["Теперь только магазин «{$second}»", [$other], $second, 1],
                ["Добавь ещё $metric", [$other, $metric], $second, 1],
                ['Покажи таблицей', [$other, $metric], $second, 1],
                ['Теперь по всей сети', [$other, $metric], null, 1],
            ];
            foreach ($steps as [$question, $requested, $branch, $month]) {
                $from = $months[$month]['first_day'];
                $to = $months[$month]['last_day'];
                $columns = implode(', ', array_map(static fn (string $key): string => $metrics[$key], $requested));
                $sql = "SELECT $columns FROM sales WHERE date >= '$from' AND date <= '$to'";
                if ($branch !== null) {
                    $sql .= ' AND warehouse = '.EvalWarehouse::literal($branch);
                }
                $turns[] = $this->fromSql($wh, 'transitions', $question, $sql, 'sales', [$from, $to], $branch === null ? [] : [$branch])->turns[0];
            }
            $entries[] = (new Scenario(hash('sha256', $turns[0]['question']), 'transitions', 'edits', 'ru', $turns))->toArray();
        }
        $json = json_encode(['dev' => $entries], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        file_put_contents($path, $json, LOCK_EX);
        file_put_contents($path.'.sha256', hash('sha256', $json), LOCK_EX);
    }

    private function freezeColumns(EvalWarehouse $wh, string $path): void
    {
        $dates = $wh->select('SELECT addMonths(toStartOfMonth(max(date)), -1) AS first_day, subtractDays(toStartOfMonth(max(date)), 1) AS last_day FROM sales')[0] ?? [];
        $start = $dates['first_day'] ?? throw new \RuntimeException('No start date');
        $end = $dates['last_day'] ?? throw new \RuntimeException('No end date');
        $measures = [
            'выручка' => 'sum(revenue)', 'количество чеков' => 'uniqExact(document_id)',
            'маржа' => 'sum(margin)', 'средний чек' => 'sum(revenue) / nullIf(uniqExact(document_id), 0)',
            'себестоимость' => 'sum(cost)', 'рентабельность' => '100 * sum(margin) / nullIf(sum(revenue), 0)',
        ];
        $keys = array_keys($measures);
        $entries = [];
        foreach ($keys as $index => $key) {
            foreach ([2, 3, 4] as $count) {
                $labels = array_slice([...$keys, ...$keys], $index, $count);
                $fields = implode(', ', array_map(static fn (string $label): string => $measures[$label], $labels));
                $last = array_pop($labels);
                $names = implode(', ', $labels).' и '.$last;
                $period = "с $start по $end";
                $where = "WHERE date >= '$start' AND date <= '$end'";
                $class = $count === 3 ? 'weekly' : 'scalar';
                $group = $class === 'weekly' ? ' GROUP BY toMonday(date) ORDER BY toMonday(date)' : '';
                $question = $names.($group === '' ? ' ' : ' по неделям ').$period;
                $entries[] = $this->fromSql($wh, $class, $question, "SELECT $fields FROM sales $where$group", 'sales', [$start, $end], [])->toArray();
            }
        }
        $json = json_encode(['dev' => $entries], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        file_put_contents($path, $json, LOCK_EX);
        file_put_contents($path.'.sha256', hash('sha256', $json), LOCK_EX);
    }

    private function freezeCatalog(EvalWarehouse $wh, string $path): void
    {
        $months = $wh->select('SELECT toStartOfMonth(date) AS first_day, toLastDayOfMonth(date) AS last_day FROM sales GROUP BY first_day,last_day HAVING uniqExact(date)=toDayOfMonth(last_day) ORDER BY first_day DESC LIMIT 2');
        if (count($months) !== 2) {
            throw new \RuntimeException('Two complete months required');
        }
        $entries = [];
        foreach ($months as $month) {
            $from = $month['first_day'];
            $to = $month['last_day'];
            $dates = "date >= '$from' AND date <= '$to'";
            $range = "с $from по $to";
            $categories = $wh->select("SELECT category, argMax(product_name, tuple(revenue, product_name)) AS item FROM sales WHERE $dates AND match(category,'^[а-яА-ЯёЁ ]{8,40}$') AND lengthUTF8(product_name) BETWEEN 12 AND 65 AND notEmpty(sku) GROUP BY category HAVING uniqExact(sku) >= 14 ORDER BY sum(revenue) DESC, category LIMIT 4");
            if (count($categories) !== 4) {
                throw new \RuntimeException('Four populated categories required');
            }
            foreach ($categories as $row) {
                $category = $row['category'];
                $where = "$dates AND category = ".EvalWarehouse::literal($category);
                $misspelt = mb_substr($category, 0, 2).mb_substr($category, 3);
                $item = $row['item'];
                $scenarios = [
                    ['category', "Выручка категории «{$category}» $range", "SELECT sum(revenue) FROM sales WHERE $where", $category],
                    ['variant', "Маржа отдела «{$misspelt}» $range", "SELECT sum(margin) FROM sales WHERE $where", $category],
                    ['product', "Выручка товара «{$item}» $range", "SELECT sum(revenue) FROM sales WHERE $dates AND product_name = ".EvalWarehouse::literal($item), $item],
                    ['rank', "Сравни топ 3 и отстающие товары по выручке в категории «{$category}» $range",
                        "SELECT sku AS identifier, total, checks FROM (
                            SELECT 1 AS side, sku, total, checks FROM (SELECT sku,sum(revenue) total,uniqExact(document_id) checks FROM sales WHERE $where GROUP BY sku ORDER BY total DESC,sku LIMIT 3)
                            UNION ALL SELECT 2 AS side, sku, total, checks FROM (SELECT sku,sum(revenue) total,uniqExact(document_id) checks FROM sales WHERE $where GROUP BY sku ORDER BY total ASC,sku DESC LIMIT 3)
                        ) ORDER BY side, if(side=1,-total,total), if(side=1,sku,'') ASC,sku DESC", $category],
                ];
                foreach ($scenarios as [$class, $question, $sql, $literal]) {
                    $entries[] = $this->fromSql($wh, $class, $question, $sql, 'sales', [$from, $to], [$literal])->toArray();
                }
            }
        }
        $json = json_encode(['dev' => $entries], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        file_put_contents($path, $json, LOCK_EX);
        file_put_contents($path.'.sha256', hash('sha256', $json), LOCK_EX);
    }
}
