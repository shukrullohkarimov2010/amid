<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Services\Analytics\AnalyticsSchema;

/** Короткая правка уже выполненной сводки. При лишних словах команда не распознаётся. */
final readonly class ReportEdit
{
    public const SALES_ALIASES = [
        'выручку' => 'revenue', 'выручка' => 'revenue', 'оборот' => 'revenue',
        'маржу' => 'margin', 'маржа' => 'margin', 'себестоимость' => 'cost',
        'средний чек' => 'average_check', 'количество чеков' => 'orders_count', 'число чеков' => 'orders_count',
        'маржинальность' => 'margin_percent', 'рентабельность' => 'margin_percent',
    ];

    /** @param list<string> $metrics */
    private function __construct(public array $metrics, public bool $network = false, public bool $byStore = false, public bool $replace = false) {}

    public static function parse(string $text, DialogueFrame $frame, bool $allowSelection = false): ?self
    {
        $plan = $frame->toPlan();
        $args = $plan->arguments;
        if ($plan->tool !== 'run_pivot_query' || empty($args['measures'])) {
            return null;
        }
        $text = trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($text)), " \n\r\t?!.");
        $text = (string) preg_replace('/^(?:а |и |теперь |тогда |пожалуйста )+/u', '', $text);
        if (preg_match('/^(?:покажи |посчитай )?(?:итого |в целом )?(?:по (?:всей )?сети|по всем магазинам|во всех магазинах)(?: в целом| суммарно)?$/uD', $text)) {
            return new self([], true, str_contains($text, 'по всем магазинам') && ! preg_match('/суммарно|в целом|итого/u', $text));
        }
        $adding = preg_match('/^(?:добавь(?:те)?|включи(?:те)?|покажи(?:те)? (?:ещ[её]|также)) (?:в (?:отч[её]т|таблицу|ответ) )?(?:ещ[её] |также )?(?:показател[ьи] )?(.+?)$/uD', $text, $match) === 1;
        if (! $adding && ! $allowSelection) {
            return null;
        }
        $selection = $adding ? $match[1] : (string) preg_replace('/^только /u', '', $text);
        $table = $args['table'] ?? 'sales';
        $schema = app(AnalyticsSchema::class);
        if (! $schema->hasTable($table)) {
            return null;
        }
        $aliases = $table === 'sales' ? self::SALES_ALIASES : [];
        foreach ($schema->measures($table) as $key => $definition) {
            $label = mb_strtolower($definition['label']);
            if (array_key_exists($label, $aliases) && $aliases[$label] !== $key) {
                $aliases[$label] = null;
            } else {
                $aliases[$label] = $key;
            }
        }
        $metrics = [];
        foreach (preg_split('/\s*,\s*| и /u', $selection) as $label) {
            if (! isset($aliases[$label])) {
                return null;
            }
            $metrics[] = $aliases[$label];
        }

        return new self(array_values(array_unique($metrics)), replace: ! $adding);
    }
}
