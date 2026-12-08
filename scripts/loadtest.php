<?php

/**
 * Нагрузочный тест чата по HTTP — тем маршрутом, по которому ходит клиент:
 * POST /api/v1/chat/stream с токеном Sanctum.
 *
 *   php scripts/loadtest.php baseline            — каждый из 10 вопросов по одному (эталон ответов)
 *   php scripts/loadtest.php concurrent N        — N пользователей одновременно, разные вопросы
 *   php scripts/loadtest.php single-user N       — один пользователь шлёт N запросов сразу
 *   php scripts/loadtest.php abuse               — оборванное соединение, длинный вопрос, без токена, кривой JSON
 *
 * Пока идут запросы, раз в секунду опрашивается /up: если встроенный
 * сервер PHP однопоточный, задержка ответа /up покажет, что чужой
 * запрос стоит в очереди за чатом.
 *
 * Результат: storage/logs/loadtest_<сценарий>.json
 */
$bases = explode(',', getenv('LOADTEST_BASE') ?: 'http://127.0.0.1:8000');
$base = $bases[0];
$tokens = json_decode((string) file_get_contents(__DIR__.'/../storage/logs/loadtest_tokens.json'), true);

if (! is_array($tokens) || $tokens === []) {
    fwrite(STDERR, "Нет токенов: сначала php scripts/loadtest_users.php setup\n");
    exit(1);
}

$questions = [
    'какая выручка за прошлый месяц',
    'топ 5 товаров по выручке за прошлый месяц',
    'сколько молока на складе',
    'выручка по категориям за прошлый месяц',
    'какой средний чек',
    'какая динамика выручки по месяцам',
    'сколько заказов за месяц',
    'что лежит на складе РЦ Центральный',
    'какой магазин заработал больше всех',
    'привет',
];

/**
 * @param  list<array{label:string, token:?string, body:string, abort_after:?float, start_at:float, headers?:list<string>}>  $jobs
 * @return array{results: list<array<string,mixed>>, pings: list<array{t:float, s:float, code:int}>}
 */
function run(string $base, array $jobs, float $maxSeconds = 900.0): array
{
    $multi = curl_multi_init();
    $t0 = microtime(true);
    $active = [];
    $results = [];
    $pings = [];
    $nextPing = 0.0;
    $pending = $jobs;

    $start = static function (array $job) use ($base, $multi, &$active): void {
        $ch = curl_init(($job['base'] ?? $base).'/api/v1/chat/stream');
        $state = ['buf' => '', 'first_byte' => null, 'first_token' => null, 'started' => microtime(true), 'aborted' => false, 'job' => $job];
        $headers = ['Content-Type: application/json', 'Accept: text/event-stream', ...($job['headers'] ?? [])];

        if ($job['token'] !== null) {
            $headers[] = 'Authorization: Bearer '.$job['token'];
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $job['body'],
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 600,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$active, $ch): int {
                $id = (int) $ch;
                $s = &$active[$id];
                $s['first_byte'] ??= microtime(true) - $s['started'];
                $s['buf'] .= $chunk;

                if ($s['first_token'] === null && str_contains($s['buf'], 'event: token')) {
                    $s['first_token'] = microtime(true) - $s['started'];
                }

                return strlen($chunk);
            },
        ]);

        curl_multi_add_handle($multi, $ch);
        $active[(int) $ch] = ['ch' => $ch] + $state;
    };

    $pingStart = static function () use ($base, $multi, &$active): void {
        $ch = curl_init("{$base}/up");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 600]);
        curl_multi_add_handle($multi, $ch);
        $active[(int) $ch] = ['ch' => $ch, 'ping' => true, 'started' => microtime(true)];
    };

    do {
        $now = microtime(true) - $t0;

        foreach ($pending as $i => $job) {
            if ($job['start_at'] <= $now) {
                $start($job);
                unset($pending[$i]);
            }
        }

        if ($now >= $nextPing && ($pending !== [] || count(array_filter($active, static fn ($a) => empty($a['ping']))) > 0)) {
            $pingStart();
            $nextPing = $now + 1.0;
        }

        // Обрыв по инициативе клиента — закрытие вкладки посреди ответа.
        foreach ($active as $id => &$s) {
            $abortAfter = $s['job']['abort_after'] ?? null;

            if (empty($s['ping']) && $abortAfter !== null && ! $s['aborted'] && microtime(true) - $s['started'] >= $abortAfter) {
                $s['aborted'] = true;
                $s['aborted_at'] = microtime(true) - $s['started'];
                curl_multi_remove_handle($multi, $s['ch']);
                $results[] = finish($s, 'aborted');
                unset($active[$id]);
            }
        }
        unset($s);

        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 0.2);

        while ($info = curl_multi_info_read($multi)) {
            $ch = $info['handle'];
            $id = (int) $ch;
            $s = $active[$id] ?? null;

            if ($s === null) {
                continue;
            }

            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $elapsed = microtime(true) - $s['started'];

            if (! empty($s['ping'])) {
                $pings[] = ['t' => round($s['started'] - $t0, 1), 's' => round($elapsed, 2), 'code' => $code];
            } else {
                $results[] = finish($s, $info['result'] === CURLE_OK ? 'ok' : 'curl_error_'.$info['result'], $code, $elapsed);
            }

            curl_multi_remove_handle($multi, $ch);
            unset($active[$id]);
        }

        $work = array_filter($active, static fn ($a) => empty($a['ping']));
    } while (($pending !== [] || $work !== []) && (microtime(true) - $t0) < $maxSeconds);

    // Пинги, которые ещё висят в очереди, считаем отдельно: их ответ не дождались.
    foreach ($active as $s) {
        if (! empty($s['ping'])) {
            $pings[] = ['t' => round($s['started'] - $t0, 1), 's' => round(microtime(true) - $s['started'], 2), 'code' => 0];
        }
    }

    return ['results' => $results, 'pings' => $pings];
}

/**
 * @param  array<string,mixed>  $s
 * @return array<string,mixed>
 */
function finish(array $s, string $status, int $code = 0, ?float $elapsed = null): array
{
    $text = '';
    $events = [];

    foreach (explode("\n\n", (string) $s['buf']) as $block) {
        if (preg_match('/^event: (\w+)\ndata: (.*)$/s', trim($block), $m)) {
            $events[$m[1]] = ($events[$m[1]] ?? 0) + 1;
            $payload = json_decode($m[2], true);

            if ($m[1] === 'token') {
                $text .= $payload['token'] ?? '';
            }

            if ($m[1] === 'replace') {
                $text = $payload['replace'] ?? $text;
            }
        }
    }

    return [
        'label' => $s['job']['label'],
        'status' => $status,
        'http' => $code,
        'first_byte_s' => isset($s['first_byte']) ? round($s['first_byte'], 2) : null,
        'first_token_s' => isset($s['first_token']) ? round($s['first_token'], 2) : null,
        'total_s' => $elapsed === null ? null : round($elapsed, 2),
        'aborted_at_s' => isset($s['aborted_at']) ? round($s['aborted_at'], 2) : null,
        'events' => $events,
        'answer' => $text,
        'raw_head' => $text === '' ? mb_substr((string) $s['buf'], 0, 400) : null,
    ];
}

function job(string $label, ?string $token, string $query, float $startAt = 0.0, ?float $abortAfter = null): array
{
    return [
        'label' => $label,
        'token' => $token,
        'body' => json_encode(['query' => $query], JSON_UNESCAPED_UNICODE),
        'abort_after' => $abortAfter,
        'start_at' => $startAt,
    ];
}

$scenario = $argv[1] ?? '';
$n = (int) ($argv[2] ?? 10);
$out = [];

switch ($scenario) {
    case 'baseline':
        foreach ($questions as $i => $q) {
            $r = run($base, [job("q{$i}", $tokens[0]['token'], $q)]);
            $out[] = $r['results'][0] ?? ['label' => "q{$i}", 'status' => 'no_result'];
            echo "q{$i} ".($r['results'][0]['total_s'] ?? '?')."s\n";
        }
        break;

    case 'concurrent':
        $jobs = [];

        for ($i = 0; $i < $n; $i++) {
            $jobs[] = ['base' => $bases[$i % count($bases)]] + job('q'.($i % 10).'@u'.$i, $tokens[$i % count($tokens)]['token'], $questions[$i % 10]);
        }

        $r = run($base, $jobs);
        $out = $r;
        break;

    case 'single-user':
        $jobs = [];

        for ($i = 0; $i < $n; $i++) {
            $jobs[] = ['base' => $bases[$i % count($bases)]] + job('q'.($i % 10).'#'.$i, $tokens[0]['token'], $questions[$i % 10]);
        }

        $r = run($base, $jobs);
        $out = $r;
        break;

    case 'abuse':
        $t = $tokens[0]['token'];
        $report = [];

        // 1. Закрыли вкладку через 3 секунды: сервер обязан остановиться или хотя бы закрыть задание.
        $r = run($base, [job('abort', $t, 'сделай abc анализ', 0.0, 3.0)]);
        $report['abort'] = $r['results'][0] ?? null;

        // 2. Запрос в 4001 символ — отказ валидации, а не работа модели.
        $r = run($base, [job('too_long', $t, str_repeat('а', 4001))]);
        $report['too_long_4001'] = $r['results'][0] ?? null;

        // 3. Без токена и с чужим токеном.
        $r = run($base, [job('no_token', null, 'выручка')]);
        $report['no_token'] = $r['results'][0] ?? null;
        $r = run($base, [job('bad_token', '999|не-токен', 'выручка')]);
        $report['bad_token'] = $r['results'][0] ?? null;

        // 4. Кривой JSON и пустое тело.
        $bad = job('bad_json', $t, '');
        $bad['body'] = '{"query": ';
        $r = run($base, [$bad]);
        $report['bad_json'] = $r['results'][0] ?? null;
        $empty = job('empty_body', $t, '');
        $empty['body'] = '';
        $r = run($base, [$empty]);
        $report['empty_body'] = $r['results'][0] ?? null;

        // 5. Запрос в 4000 символов — допустимый предел: сколько стоит один такой.
        $r = run($base, [job('long_4000', $t, str_repeat('выручка ', 500))]);
        $report['long_4000'] = $r['results'][0] ?? null;

        $out = $report;
        break;

    default:
        echo "Использование: baseline | concurrent N | single-user N | abuse\n";
        exit(1);
}

$name = $scenario.(in_array($scenario, ['concurrent', 'single-user'], true) ? "_{$n}" : '').(getenv('LOADTEST_TAG') ? '_'.getenv('LOADTEST_TAG') : '');
file_put_contents(
    __DIR__."/../storage/logs/loadtest_{$name}.json",
    json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE),
);

if (isset($out['results'])) {
    foreach ($out['results'] as $row) {
        printf("%-14s %-8s http=%d ttfb=%ss first_token=%ss total=%ss\n", $row['label'], $row['status'], $row['http'], $row['first_byte_s'] ?? '-', $row['first_token_s'] ?? '-', $row['total_s'] ?? '-');
    }

    $lat = array_column($out['pings'], 's');
    sort($lat);
    printf("Пингов /up: %d, медиана %.2fs, максимум %.2fs\n", count($lat), $lat[intdiv(count($lat), 2)] ?? 0, end($lat) ?: 0);
}

echo "Результат: storage/logs/loadtest_{$name}.json\n";
