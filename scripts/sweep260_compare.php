<?php

/**
 * Сравнение двух прогонов sweep260: до исправлений и после.
 *
 *   php scripts/sweep260_compare.php [до.json] [после.json] [--all]
 *
 * Показывает вопросы, у которых изменился набор инструментов или состав чисел в ответе, —
 * по ним человек и решает, исправление это или регрессия. Без --all печатаются только отличия.
 */
$args = array_values(array_filter(array_slice($argv, 1), static fn (string $a): bool => ! str_starts_with($a, '--')));
$all = in_array('--all', $argv, true);

$before = json_decode((string) file_get_contents($args[0] ?? __DIR__.'/../storage/logs/sweep260_before.json'), true) ?: [];
$after = json_decode((string) file_get_contents($args[1] ?? __DIR__.'/../storage/logs/sweep260.json'), true) ?: [];

$afterByN = array_column($after, null, 'n');

/** Числа из 4+ цифр: по ним видно, что ответ стал другим по существу, а не по словам. */
$numbers = static function (string $text): array {
    // Оговорка о происхождении витрины («выгрузка от …, порт 3300») числами ответа не является.
    $text = (string) preg_replace('/\*Источник:\*.*?(?:\n\n|---|$)/su', ' ', $text);

    preg_match_all('/\d[\d\s\x{00a0}\x{202f}]*\d/u', $text, $matches);
    $out = array_map(static fn (string $n): string => preg_replace('/\D/', '', $n), $matches[0]);

    return array_values(array_unique(array_filter($out, static fn (string $n): bool => strlen($n) >= 4)));
};

$changed = 0;
$same = 0;
$missing = 0;

foreach ($before as $row) {
    $now = $afterByN[$row['n']] ?? null;

    if ($now === null) {
        $missing++;

        continue;
    }

    $toolsBefore = array_values(array_unique($row['tools']));
    $toolsNow = array_values(array_unique($now['tools']));
    $sameTools = $toolsBefore === $toolsNow;
    $sameNumbers = $numbers($row['answer']) === $numbers($now['answer']);

    if ($sameTools && $sameNumbers && ! $all) {
        $same++;

        continue;
    }

    $changed++;
    echo "#{$row['n']} {$row['question']}\n";
    echo '  до:    ['.implode(',', $toolsBefore).'] '.mb_substr(str_replace("\n", ' ', preg_replace('/\s*---.*$/su', '', $row['answer'])), 0, 260)."\n";
    echo '  после: ['.implode(',', $toolsNow).'] '.mb_substr(str_replace("\n", ' ', preg_replace('/\s*---.*$/su', '', $now['answer'])), 0, 260)."\n";

    if ($now['flags'] !== []) {
        echo '  флаги: '.implode(',', $now['flags'])."\n";
    }
}

echo "\nИзменились: {$changed}, без изменений: {$same}, нет в новом прогоне: {$missing}\n";
