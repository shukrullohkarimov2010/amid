<?php

/** Агент I: раз в секунду печатает Threads_connected MySQL (учётка QA-приложения). Останавливается убийством процесса. */
$creds = parse_ini_file(__DIR__.'/../storage/app/qa/_creds.env');
$pdo = new PDO("mysql:host={$creds['QA_DB_HOST']};port={$creds['QA_DB_PORT']};dbname={$creds['QA_APP_SCHEMA']}", $creds['QA_APP_USER'], $creds['QA_APP_PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
while (true) {
    $row = $pdo->query("SHOW STATUS WHERE Variable_name IN ('Threads_connected','Threads_running')")->fetchAll(PDO::FETCH_KEY_PAIR);
    echo json_encode(['t' => microtime(true), 'conn' => (int) $row['Threads_connected'], 'run' => (int) $row['Threads_running']])."\n";
    usleep(1000000);
}
