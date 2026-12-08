<?php

/**
 * QA: эталонные значения для вопросов к данным — независимые SQL-запросы к distributor_warehouse_test
 * (учётка только на чтение). Это числа, с которыми сверяется ответ чата, а не то, что строит ИИ.
 *
 *   . scripts/qa_env.sh && php scripts/qa_oracle.php
 */
$creds = parse_ini_file(__DIR__.'/../storage/app/qa/_creds.env');
$pdo = new PDO(
    "mysql:host={$creds['QA_DB_HOST']};port={$creds['QA_DB_PORT']};dbname={$creds['QA_DW_SCHEMA']};charset=utf8mb4",
    $creds['QA_DW_READER_USER'],
    $creds['QA_DW_READER_PASSWORD'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
);

$checks = [
    'O01 товаров в номенклатуре (IsFolder=0)' => 'SELECT COUNT(*) AS n FROM Catalog_Nomenclature WHERE IsFolder = 0',
    'O02 выручка за октябрь 2026' => "SELECT ROUND(SUM(Amount),2) AS revenue, ROUND(SUM(Amount-Cost),2) AS margin, COUNT(DISTINCT Document_Number) AS docs FROM Document_SalesLines WHERE Period BETWEEN '2026-10-01' AND '2026-10-31'",
    'O03 выручка за сентябрь 2026 (данные с 17.09)' => "SELECT ROUND(SUM(Amount),2) AS revenue, MIN(Period) AS first_day FROM Document_SalesLines WHERE Period BETWEEN '2026-09-01' AND '2026-09-30'",
    'O05 топ-5 товаров по выручке за октябрь' => "SELECT Code, Description, ROUND(SUM(Amount),2) AS revenue FROM Document_SalesLines WHERE Period BETWEEN '2026-10-01' AND '2026-10-31' GROUP BY Code, Description ORDER BY revenue DESC LIMIT 5",
    'O06 топ-10 магазинов по выручке за ноябрь (1–15)' => "SELECT Warehouse, ROUND(SUM(Amount),2) AS revenue FROM Document_SalesLines WHERE Period BETWEEN '2026-11-01' AND '2026-11-30' GROUP BY Warehouse ORDER BY revenue DESC LIMIT 10",
    'O07 продано молочной продукции «молок*» за октябрь' => "SELECT ROUND(SUM(Quantity),3) AS qty, ROUND(SUM(Amount),2) AS revenue FROM Document_SalesLines WHERE Period BETWEEN '2026-10-01' AND '2026-10-31' AND (Description LIKE 'Молоко%' OR Description LIKE '% Молоко%')",
    'O08 товар MILK-00001' => "SELECT Code, Description, Category, Unit, Price FROM Catalog_Nomenclature WHERE Code = 'MILK-00001'",
    'O10 самый дорогой товар' => 'SELECT Code, Description, Price FROM Catalog_Nomenclature ORDER BY Price DESC LIMIT 1',
    'O11 самый дешёвый товар' => 'SELECT Code, Description, Price FROM Catalog_Nomenclature ORDER BY Price ASC LIMIT 1',
    'O12 средняя цена, Молочные продукты' => "SELECT ROUND(AVG(Price),2) AS avg_price, COUNT(*) AS n FROM Catalog_Nomenclature WHERE Category = 'Молочные продукты'",
    'O13 остатки MILK-00001 по складам (топ-3)' => "SELECT s.Warehouse, s.Quantity, s.Period FROM Register_StockBalances s JOIN Catalog_Nomenclature n ON n.Ref_Key = s.Nomenclature_Key WHERE n.Code = 'MILK-00001' ORDER BY s.Quantity DESC LIMIT 3",
    'O15 позиций с нулевым остатком' => 'SELECT COUNT(*) AS n FROM Register_StockBalances WHERE Quantity = 0',
    'O17 выручка за 3 октября 2026' => "SELECT ROUND(SUM(Amount),2) AS revenue FROM Document_SalesLines WHERE Period = '2026-10-03'",
    'O18 выручка по категориям, октябрь (топ-3)' => "SELECT Category, ROUND(SUM(Amount),2) AS revenue FROM Document_SalesLines WHERE Period BETWEEN '2026-10-01' AND '2026-10-31' GROUP BY Category ORDER BY revenue DESC LIMIT 3",
    'O19 средний чек за октябрь' => "SELECT ROUND(SUM(Amount)/COUNT(DISTINCT Document_Number),2) AS avg_check, COUNT(DISTINCT Document_Number) AS docs FROM Document_SalesLines WHERE Period BETWEEN '2026-10-01' AND '2026-10-31'",
    'O20 магазинов (без РЦ)' => 'SELECT COUNT(*) AS stores FROM Catalog_Stores WHERE IsDistributionCenter = 0',
    'O21 самый большой магазин по площади' => 'SELECT Description, City, Area_M2 FROM Catalog_Stores WHERE IsDistributionCenter = 0 ORDER BY Area_M2 DESC LIMIT 1',
    'O22 город с наибольшим числом магазинов' => 'SELECT City, COUNT(*) AS n FROM Catalog_Stores WHERE IsDistributionCenter = 0 GROUP BY City ORDER BY n DESC, City LIMIT 3',
    'O26 выручка Гипермаркет Москва Северный, октябрь' => "SELECT ROUND(SUM(Amount),2) AS revenue FROM Document_SalesLines WHERE Warehouse = 'Гипермаркет Москва Северный' AND Period BETWEEN '2026-10-01' AND '2026-10-31'",
    'O29 товаров без продаж в октябре' => "SELECT COUNT(*) AS n FROM Catalog_Nomenclature n WHERE IsFolder = 0 AND NOT EXISTS (SELECT 1 FROM Document_SalesLines s WHERE s.Code = n.Code AND s.Period BETWEEN '2026-10-01' AND '2026-10-31')",
    'O34 маржа за октябрь' => "SELECT ROUND(SUM(Amount-Cost),2) AS margin FROM Document_SalesLines WHERE Period BETWEEN '2026-10-01' AND '2026-10-31'",
    'O35 чеков за октябрь' => "SELECT COUNT(DISTINCT Document_Number) AS docs FROM Document_SalesLines WHERE Period BETWEEN '2026-10-01' AND '2026-10-31'",
    'O38 последние 5 строк продаж' => 'SELECT Id, Period, Code, Amount FROM Document_SalesLines ORDER BY Period DESC, Id DESC LIMIT 5',
    'O39 выручка за всё время' => 'SELECT ROUND(SUM(Amount),2) AS revenue, MIN(Period) AS first_day, MAX(Period) AS last_day FROM Document_SalesLines',
    'O40 дубликаты Code в номенклатуре' => 'SELECT COUNT(*) AS dup FROM (SELECT Code FROM Catalog_Nomenclature GROUP BY Code HAVING COUNT(*) > 1) d',
    'O41 NULL в Category' => 'SELECT COUNT(*) AS n FROM Catalog_Nomenclature WHERE Category IS NULL',
    'O42 несуществующий код XXXX-99999' => "SELECT COUNT(*) AS n FROM Catalog_Nomenclature WHERE Code = 'XXXX-99999'",
];

foreach ($checks as $name => $sql) {
    echo $name, "\n    ", json_encode($pdo->query($sql)->fetchAll(), JSON_UNESCAPED_UNICODE), "\n";
}
