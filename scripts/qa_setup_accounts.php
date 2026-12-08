<?php

/**
 * QA: изолированные учётные записи и копия служебной схемы приложения.
 *
 *   php scripts/qa_setup_accounts.php
 *
 * Что делает (и только это):
 *  - создаёт схему `amid_ai_qa` — пустую служебную схему приложения для проверок чата
 *    (реальная схема `amid-ai` НЕ затрагивается);
 *  - создаёт учётку `qa_app` с правами ТОЛЬКО на `amid_ai_qa` (проверка принципа
 *    наименьших привилегий: чужие схемы ей недоступны);
 *  - создаёт учётку `qa_dw_reader` с правом SELECT ТОЛЬКО на `distributor_warehouse_test`
 *    и убирает слабую `one_c_reader@%`, созданную create_supermarkets_mysql.php;
 *  - пароли генерируются случайно и пишутся в storage/app/qa/_creds.env
 *    (каталог storage закрыт от веба). В отчёты пароли не копируются.
 *
 * Права root и чужие схемы не меняются.
 */

require __DIR__.'/../vendor/autoload.php';

use Illuminate\Contracts\Console\Kernel;

$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$connection = config('database.connections.mysql');
$host = (string) $connection['host'];
$port = (int) $connection['port'];

$pdo = new PDO(
    "mysql:host={$host};port={$port};charset=utf8mb4",
    (string) $connection['username'],
    (string) $connection['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);

$appSchema = 'amid_ai_qa';
$dwSchema = 'distributor_warehouse_test';

$exists = (int) $pdo->query('SELECT count(*) FROM information_schema.schemata WHERE schema_name = '.$pdo->quote($dwSchema))->fetchColumn();

if ($exists === 0) {
    fwrite(STDERR, "Нет схемы {$dwSchema}: сначала scripts/create_supermarkets_mysql.php --db={$dwSchema}\n");
    exit(1);
}

$credsFile = __DIR__.'/../storage/app/qa/_creds.env';
@mkdir(dirname($credsFile), 0775, true);

$existing = is_file($credsFile) ? (parse_ini_file($credsFile) ?: []) : [];
$appPassword = (string) ($existing['QA_APP_PASSWORD'] ?? bin2hex(random_bytes(12)));
$readerPassword = (string) ($existing['QA_DW_READER_PASSWORD'] ?? bin2hex(random_bytes(12)));

$pdo->exec("CREATE DATABASE IF NOT EXISTS `{$appSchema}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$pdo->exec("CREATE USER IF NOT EXISTS 'qa_app'@'%' IDENTIFIED BY '{$appPassword}'");
$pdo->exec("ALTER USER 'qa_app'@'%' IDENTIFIED BY '{$appPassword}'");
$pdo->exec("GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES, LOCK TABLES ON `{$appSchema}`.* TO 'qa_app'@'%'");

$pdo->exec("CREATE USER IF NOT EXISTS 'qa_dw_reader'@'%' IDENTIFIED BY '{$readerPassword}'");
$pdo->exec("ALTER USER 'qa_dw_reader'@'%' IDENTIFIED BY '{$readerPassword}'");
$pdo->exec("GRANT SELECT ON `{$dwSchema}`.* TO 'qa_dw_reader'@'%'");

// Слабая учётка с публичным паролем из примера больше не нужна: убираем только её.
$pdo->exec("DROP USER IF EXISTS 'one_c_reader'@'%'");
$pdo->exec('FLUSH PRIVILEGES');

file_put_contents($credsFile, implode("\n", [
    '# Тестовые учётки QA. Не коммитить, не копировать в отчёты.',
    "QA_DB_HOST={$host}",
    "QA_DB_PORT={$port}",
    "QA_APP_SCHEMA={$appSchema}",
    'QA_APP_USER=qa_app',
    "QA_APP_PASSWORD={$appPassword}",
    "QA_DW_SCHEMA={$dwSchema}",
    'QA_DW_READER_USER=qa_dw_reader',
    "QA_DW_READER_PASSWORD={$readerPassword}",
    '',
]));

echo "Готово: схема {$appSchema}, учётки qa_app, qa_dw_reader. Пароли: storage/app/qa/_creds.env\n";
