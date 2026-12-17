<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\DTO\Analytics\PivotSpec;
use App\Exceptions\CategoryScopeViolationException;
use App\Services\Agent\QueryPlanner;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\QueryCompiler;
use App\Services\Authorization\AccessScope;
use App\Services\Evaluation\EvalWarehouse;
use App\Services\Evaluation\UserDirectory;
use App\Services\Tools\PivotQueryTool;
use Illuminate\Console\Command;
use RuntimeException;

final class WarehouseCoverage extends Command
{
    protected $signature = 'audit:coverage {--breakdowns : Reconcile sales group keys and measures with independent SQL} {--compile : Check all measure expressions against the live schema} {--roles : Compare scoped row counts for QA users}';

    protected $description = 'Проверка соответствия каталога реальной витрине QA без публикации новых полей';

    public function handle(AnalyticsSchema $schema): int
    {
        config(['cache.default' => 'array']);
        $directory = new UserDirectory;
        $wh = EvalWarehouse::fromConfig();
        $rows = $wh->select('SELECT table,name,type FROM system.columns WHERE database=currentDatabase() ORDER BY table,position');
        if (! $rows) {
            throw new RuntimeException('Empty schema');
        }
        $catalog = [];
        foreach ($schema->tables() as $name) {
            $catalog[$name] = array_keys($schema->columns($name));
        }
        $result = self::compare($rows, $catalog);
        $result['type_mismatches'] = self::typeMismatches($rows, $schema);
        $compiled = 0;
        if ($this->option('compile')) {
            foreach (array_intersect($schema->tables(), array_unique(array_column($rows, 'table'))) as $table) {
                $measures = $schema->measures($table);
                $expressions = [];
                foreach ($measures as $name => $measure) {
                    $expressions[] = $measure['expression'].' AS m_'.$name;
                }
                if ($expressions !== []) {
                    $wh->select('SELECT '.implode(', ', $expressions).' FROM '.$schema->qualifiedName($table).' WHERE 0 LIMIT 1');
                    $compiled += count($measures);
                }
            }
        }
        if ($this->option('roles')) {
            $compiler = app(QueryCompiler::class);
            $pivot = app(PivotQueryTool::class);
            $physical = array_intersect($schema->tables(), array_unique(array_column($rows, 'table')));
            foreach ($directory->rolesForGenerator() as $role => $users) {
                $user = $directory->userFor($role);
                $categories = $users[0]['categories'];
                $matrix = ['allowed' => [], 'denied' => [], 'mismatches' => []];
                foreach ($physical as $table) {
                    $expected = $users[0]['analytics'] && ($categories === null || ($categories !== [] && $schema->hasColumn($table, 'category')));
                    $where = null;
                    if ($pivot->authorized($user)) {
                        try {
                            $where = AccessScope::runFor($user, static function () use ($compiler, $table, $schema): string {
                                $predicate = $compiler->compileWhere($table, null, []);
                                AccessScope::assertScoped('SELECT count() FROM '.$schema->qualifiedName($table).' WHERE '.$predicate);

                                return $predicate;
                            });
                        } catch (CategoryScopeViolationException) {
                            $where = null;
                        }
                    }
                    $matrix[$where === null ? 'denied' : 'allowed'][] = $table;
                    if (($where !== null) !== $expected) {
                        $matrix['mismatches'][] = $table;
                    } elseif ($expected && $where !== null) {
                        $reference = $categories === null ? '1' : 'category IN ('.implode(',', array_map(EvalWarehouse::literal(...), $categories)).')';
                        $row = $wh->select("SELECT countIf(($where) != ($reference)) AS differences FROM ".$schema->qualifiedName($table).' LIMIT 1')[0] ?? [];
                        if (! isset($row['differences']) || (int) $row['differences'] !== 0) {
                            $matrix['mismatches'][] = $table;
                        }
                    }
                }
                $result['roles'][$role] = $matrix;
            }
        }
        if ($this->option('breakdowns')) {
            $user = $directory->userFor('admin');
            if ($user === null || ! app(PivotQueryTool::class)->authorized($user)) {
                throw new RuntimeException('QA analytics admin required');
            }
            $result['breakdowns'] = AccessScope::runFor($user, fn (): array => $this->reconcileBreakdowns($wh, $schema));
        }
        $this->line(json_encode($result + ['compiled' => $compiled], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        if ($this->option('roles') && (count($result['roles'] ?? []) !== 5 || array_filter(array_column($result['roles'], 'mismatches')) !== [])) {
            return self::FAILURE;
        }

        return ($result['breakdowns']['mismatches'] ?? 0) === 0 && $result['type_mismatches'] === [] && $result['unmapped'] === [] && $result['missing_fields'] === [] && $result['missing_tables'] === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  list<array{table:string,name:string,type:string}>  $rows
     * @param  array<string,list<string>>  $catalog
     * @return array{physical:int,visible:int,unmapped:list<string>,separate:list<string>,missing_tables:list<string>,missing_fields:list<string>}
     */
    public static function compare(array $rows, array $catalog): array
    {
        $physical = [];
        $unmapped = [];
        $separate = [];
        $missing = [];
        $seen = 0;
        foreach ($rows as $row) {
            $table = $row['table'];
            $name = $row['name'];
            $physical[$table][] = $name;
            if (in_array($name, $catalog[$table] ?? [], true)) {
                $seen++;
            } elseif (self::reviewedOutsideCatalog($table, $name, $catalog)) {
                $separate[] = "$table.$name";
            } else {
                $unmapped[] = "$table.$name";
            }
        }
        foreach (array_intersect_key($catalog, $physical) as $table => $columns) {
            foreach (array_diff($columns, $physical[$table]) as $column) {
                $missing[] = "$table.$column";
            }
        }

        return ['physical' => count($rows), 'visible' => $seen, 'unmapped' => $unmapped, 'separate' => $separate,
            'missing_tables' => array_values(array_diff(array_keys($catalog), array_keys($physical))), 'missing_fields' => $missing];
    }

    /**
     * @param  list<array{table:string,name:string,type:string}>  $rows
     * @return array<string,array{expected:string,actual:string}>
     */
    public static function typeMismatches(array $rows, AnalyticsSchema $schema): array
    {
        $mismatches = [];
        foreach ($rows as $row) {
            $table = $row['table'];
            $name = $row['name'];
            if (! $schema->hasTable($table) || ! $schema->hasColumn($table, $name)) {
                continue;
            }
            $expected = $schema->columnType($table, $name);
            $type = $row['type'];
            while (preg_match('/^(?:Nullable|LowCardinality)\((.+)\)$/D', $type, $match)) {
                $type = $match[1];
            }
            $actual = match (true) {
                preg_match('/^(?:U?Int\d+|Float\d+|Decimal(?:\d+)?\(.+\)|Bool)$/D', $type) === 1 => 'number',
                preg_match('/^(?:String|FixedString\(\d+\))$/D', $type) === 1 => 'string',
                in_array($type, ['Date', 'Date32'], true) => 'date',
                str_starts_with($type, 'DateTime') => 'datetime',
                default => null,
            };
            if ($actual !== $expected) {
                $mismatches[$table.'.'.$name] = ['expected' => $expected, 'actual' => $row['type']];
            }
        }

        return $mismatches;
    }

    /** @param array<string,list<string>> $catalog */
    private static function reviewedOutsideCatalog(string $table, string $name, array $catalog): bool
    {
        if (preg_match('/^dataset_\d+$/D', $table)) {
            return true;
        }
        $source = str_ends_with($table, '_prev') ? substr($table, 0, -5) : $table;
        $fields = match ($source) {
            'stores' => ['code', 'name', 'city', 'format', 'area_m2', 'opened', 'is_distribution_center', 'updated_at', 'ref_key'],
            'departments' => ['department', 'category', 'skus', 'updated_at'],
            'department_list' => ['code', 'name', 'ref_key', 'updated_at'],
            'suppliers' => ['ref_key', 'code', 'name', 'is_group', 'is_deleted'],
            'etl_runs' => ['finished_at', 'source_base_url', 'source_odata_url', 'sales_rows', 'full_reload'],
            'contracts', 'nomenclature' => ['ref_key'],
            'sales', 'stock' => ['line_id'],
            default => [],
        };

        return in_array($name, $fields, true) || ($source !== $table && in_array($name, $catalog[$source] ?? [], true));
    }

    /** @return array{rows:int,values:int,mismatches:int} */
    private function reconcileBreakdowns(EvalWarehouse $wh, AnalyticsSchema $schema): array
    {
        $window = $wh->select('SELECT addMonths(toStartOfMonth(max(date)), -1) AS first_day, subtractDays(toStartOfMonth(max(date)), 1) AS last_day FROM sales')[0] ?? [];
        $start = $window['first_day'] ?? throw new RuntimeException('Missing first day');
        $end = $window['last_day'] ?? throw new RuntimeException('Missing last day');
        $plans = app(QueryPlanner::class)->planAll("Выручка, маржа и средний чек по неделям и магазинам с $start по $end");
        if (count($plans) !== 1 || $plans[0]->tool !== 'run_pivot_query') {
            throw new RuntimeException('Expected one pivot');
        }

        $spec = PivotSpec::fromArray($plans[0]->arguments, $schema, app(PeriodResolver::class));
        $sql = app(QueryCompiler::class)->compile($spec);
        AccessScope::assertScoped($sql);
        $actual = $wh->select($sql);
        $expected = $wh->select("SELECT week_start, branch, sum(turnover) AS revenue, sum(gross_margin) AS margin,
            avg(turnover) AS average_check FROM (
                SELECT toStartOfWeek(date, 1) AS week_start, warehouse AS branch, document_id,
                       sum(revenue) AS turnover, sum(margin) AS gross_margin
                FROM sales WHERE date BETWEEN '$start' AND '$end'
                GROUP BY week_start, branch, document_id
            ) GROUP BY week_start, branch ORDER BY week_start, branch LIMIT 1001");
        if ($expected === [] || count($expected) > PivotSpec::MAX_LIMIT) {
            throw new RuntimeException('Cannot verify entire monthly selection');
        }

        return self::compareGroups($expected, $actual);
    }

    /**
     * @param  list<array<string,mixed>>  $expected
     * @param  list<array<string,mixed>>  $actual
     * @return array{rows:int,values:int,mismatches:int}
     */
    public static function compareGroups(array $expected, array $actual): array
    {
        $mismatches = abs(count($expected) - count($actual));
        $values = 0;
        foreach ($expected as $index => $reference) {
            $row = $actual[$index] ?? [];
            if (($row['d_week'] ?? null) !== $reference['week_start'] || ($row['d_warehouse'] ?? null) !== $reference['branch']) {
                $mismatches++;
            }
            foreach (['revenue', 'margin', 'average_check'] as $metric) {
                $value = $row['m_'.$metric] ?? null;
                if (! is_numeric($value) || ! is_numeric($reference[$metric]) || abs($value - $reference[$metric]) > 0.005) {
                    $mismatches++;
                }
                $values++;
            }
        }

        return ['rows' => count($expected), 'values' => $values, 'mismatches' => $mismatches];
    }
}
