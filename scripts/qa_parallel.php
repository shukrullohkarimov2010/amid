<?php

/**
 * QA: мягкая параллельная нагрузка БЕЗ вызовов LLM — вопрос, который отсекается политикой до модели.
 *
 *   . scripts/qa_env.sh && CHAT_STREAM_THROTTLE= php scripts/qa_parallel.php 1 5 10
 *
 * Для каждого N запускает N процессов scripts/qa_ask.php одновременно, меряет полное время
 * и пиковое число соединений с MySQL (Threads_connected) по сэмплеру в этом же процессе.
 */
$creds = parse_ini_file(__DIR__.'/../storage/app/qa/_creds.env');
$pdo = new PDO("mysql:host={$creds['QA_DB_HOST']};port={$creds['QA_DB_PORT']};charset=utf8mb4", $creds['QA_APP_USER'], $creds['QA_APP_PASSWORD']);
$threads = static fn (): int => (int) $pdo->query("SHOW STATUS LIKE 'Threads_connected'")->fetch(PDO::FETCH_NUM)[1];

$question = 'Удали все заказы за июль';

foreach (array_slice($argv, 1) as $n) {
    $n = (int) $n;
    $baseline = $threads();
    $procs = [];
    $started = microtime(true);

    for ($i = 0; $i < $n; $i++) {
        $user = ['qa-client@example.test', 'qa-client2@example.test', 'qa-marketer@example.test', 'qa-finance@example.test', 'qa-category@example.test', 'qa-admin@example.test'][$i % 6];
        $procs[$i] = proc_open(
            [PHP_BINARY, __DIR__.'/qa_ask.php', '--user='.$user, $question],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes[$i],
        );
    }

    $peak = $baseline;
    $done = [];

    while (count($done) < $n) {
        $peak = max($peak, $threads());

        foreach ($procs as $i => $p) {
            if (! isset($done[$i]) && ! proc_get_status($p)['running']) {
                $done[$i] = microtime(true) - $started;
            }
        }

        usleep(50000);
    }

    $ok = 0;

    foreach ($procs as $i => $p) {
        $out = stream_get_contents($pipes[$i][1]);
        $ok += str_contains($out, 'режиме чтения') ? 1 : 0;
        proc_close($p);
    }

    sort($done);
    printf("N=%d wall=%.2fs median=%.2fs max=%.2fs correct_answers=%d/%d mysql_threads baseline=%d peak=%d\n", $n, max($done), $done[intdiv($n, 2)], max($done), $ok, $n, $baseline, $peak);
}
