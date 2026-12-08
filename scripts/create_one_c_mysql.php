<?php

/**
 * Пробная база 1С в MySQL — чтобы проверить интеграцию на живом соединении,
 * а не на подставном ответе.
 *
 * Создаётся то, что действительно лежит в базе 1С: справочник номенклатуры,
 * справочник подразделений и регистр остатков. Данных немного — задача
 * не в объёме, а в том, чтобы страница настроек могла к ним подключиться
 * и показать состав базы.
 *
 * База создаётся НА ТОМ ЖЕ СЕРВЕРЕ, которым пользуется само приложение.
 *
 * Первая редакция скрипта брала адрес из головы — 127.127.126.26:3306,
 * тот сервер MySQL, который я поднял из модулей OSPanel. У пользователя же
 * рабочий сервер стоит на 127.0.0.1:3300, и созданной базы он не увидел
 * вовсе: она лежала на другом сервере. Поэтому адрес берётся из настроек
 * приложения, а не задаётся здесь.
 *
 * Отдельно заводится учётная запись ТОЛЬКО НА ЧТЕНИЕ: страница настроек
 * прямо просит такую, и проверять интеграцию под root означало бы
 * проверить её не в том режиме, в каком она будет работать.
 */

require __DIR__.'/../vendor/autoload.php';

use Illuminate\Contracts\Console\Kernel;

$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$connection = config('database.connections.mysql');

$host = (string) $connection['host'];
$port = (int) $connection['port'];
$rootUser = (string) $connection['username'];
$rootPassword = (string) $connection['password'];

$database = 'one_c_probe';
$reader = 'one_c_reader';
$readerPassword = 'probe-only-read';

echo "Сервер приложения: {$host}:{$port}\n";

$pdo = new PDO(
    "mysql:host={$host};port={$port};charset=utf8mb4",
    $rootUser,
    $rootPassword,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);

$pdo->exec("CREATE DATABASE IF NOT EXISTS `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("USE `{$database}`");

$pdo->exec('CREATE TABLE IF NOT EXISTS `Catalog_Nomenclature` (
    `Ref_Key` CHAR(36) NOT NULL PRIMARY KEY,
    `Code` VARCHAR(32) NOT NULL,
    `Description` VARCHAR(255) NOT NULL,
    `Category` VARCHAR(128) NOT NULL,
    `Unit` VARCHAR(16) NOT NULL,
    `Price` DECIMAL(12,2) NOT NULL,
    `IsFolder` TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

$pdo->exec('CREATE TABLE IF NOT EXISTS `Catalog_Departments` (
    `Ref_Key` CHAR(36) NOT NULL PRIMARY KEY,
    `Code` VARCHAR(32) NOT NULL,
    `Description` VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

$pdo->exec('CREATE TABLE IF NOT EXISTS `Register_StockBalances` (
    `Id` INT AUTO_INCREMENT PRIMARY KEY,
    `Nomenclature_Key` CHAR(36) NOT NULL,
    `Warehouse` VARCHAR(128) NOT NULL,
    `Quantity` DECIMAL(12,3) NOT NULL,
    `Period` DATE NOT NULL,
    KEY `idx_nomenclature` (`Nomenclature_Key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

$pdo->exec('DELETE FROM `Register_StockBalances`');
$pdo->exec('DELETE FROM `Catalog_Nomenclature`');
$pdo->exec('DELETE FROM `Catalog_Departments`');

$nomenclature = [
    ['NOM-00001', 'Молоко «Заря Полей» 1 л', 'Молочные продукты', 'шт', 78.90],
    ['NOM-00002', 'Лимонад «Аква Лайн» 0,33 л', 'Напитки безалкогольные', 'шт', 71.90],
    ['NOM-00003', 'Хлеб «Ржаной Ряд» 400 г', 'Хлеб и выпечка', 'шт', 54.90],
    ['NOM-00004', 'Сыр «Белая Ферма» 45%', 'Молочные продукты', 'кг', 899.00],
    ['NOM-00005', 'Майонез «Житница» 400 г', 'Бакалея', 'шт', 129.90],
];

$insertNomenclature = $pdo->prepare(
    'INSERT INTO `Catalog_Nomenclature` (`Ref_Key`, `Code`, `Description`, `Category`, `Unit`, `Price`) '
    .'VALUES (:ref, :code, :name, :category, :unit, :price)',
);

$keys = [];

foreach ($nomenclature as [$code, $name, $category, $unit, $price]) {
    $ref = sprintf('%08x-0000-4000-8000-%012x', crc32($code), abs(crc32($name)));
    $keys[$code] = $ref;

    $insertNomenclature->execute([
        'ref' => $ref,
        'code' => $code,
        'name' => $name,
        'category' => $category,
        'unit' => $unit,
        'price' => $price,
    ]);
}

$departments = [
    ['DEP-001', 'Свежие продукты'],
    ['DEP-002', 'Бакалея и заморозка'],
    ['DEP-003', 'Напитки и табак'],
];

$insertDepartment = $pdo->prepare(
    'INSERT INTO `Catalog_Departments` (`Ref_Key`, `Code`, `Description`) VALUES (:ref, :code, :name)',
);

foreach ($departments as [$code, $name]) {
    $insertDepartment->execute([
        'ref' => sprintf('%08x-0000-4000-9000-%012x', crc32($code), abs(crc32($name))),
        'code' => $code,
        'name' => $name,
    ]);
}

$insertStock = $pdo->prepare(
    'INSERT INTO `Register_StockBalances` (`Nomenclature_Key`, `Warehouse`, `Quantity`, `Period`) '
    .'VALUES (:ref, :warehouse, :quantity, :period)',
);

$warehouses = ['Гипермаркет Север', 'Гипермаркет Юг', 'РЦ Центральный'];
$quantity = 40;

foreach ($keys as $ref) {
    foreach ($warehouses as $warehouse) {
        $insertStock->execute([
            'ref' => $ref,
            'warehouse' => $warehouse,
            'quantity' => $quantity,
            'period' => '2026-08-13',
        ]);

        $quantity += 17;
    }
}

// Учётная запись только на чтение — именно та, под которой приложение
// и должно ходить в базу 1С.
$pdo->exec("DROP USER IF EXISTS '{$reader}'@'%'");
$pdo->exec("CREATE USER '{$reader}'@'%' IDENTIFIED BY '{$readerPassword}'");
$pdo->exec("GRANT SELECT ON `{$database}`.* TO '{$reader}'@'%'");
$pdo->exec('FLUSH PRIVILEGES');

$counts = [];

foreach (['Catalog_Nomenclature', 'Catalog_Departments', 'Register_StockBalances'] as $table) {
    $counts[$table] = (int) $pdo->query("SELECT count(*) FROM `{$table}`")->fetchColumn();
}

echo "База «{$database}» создана на {$host}:{$port}.\n";

foreach ($counts as $table => $rows) {
    printf("  %-26s %d строк\n", $table, $rows);
}

echo "Учётная запись только на чтение: {$reader} / {$readerPassword}\n";
