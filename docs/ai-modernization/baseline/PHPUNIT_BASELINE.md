# Исходный прогон автотестов (точка «до»)

Команда: `php artisan test --compact`, 2026-12-13, ветка `feature/ai-modernization-v2-20261213` на незакоммиченном состоянии `bb508f3` (21 изменение в рабочем дереве, см. `DECISIONS.md` §1).
Сырой вывод: `phpunit-baseline-raw.txt`.

| Показатель | Значение |
|---|---|
| Прошло | 4 594 (15 431 проверка) |
| Упало | 2 |
| Пропущено | 4 |
| Время | 865 с (~14,4 мин) |

## Два исходных падения (не регрессии этой работы)

| Тест | Причина | Класс проблемы |
|---|---|---|
| `PanelSpeaksRussianTest › every warehouse field has a russian title` | Поле витрины `sales.average_line_price` добавлено в `AnalyticsSchema` (незакоммиченная правка предыдущей сессии), а русской подписи в `Measures::TITLES` для него нет. | Мелкий дефект: рассинхрон схемы и словаря подписей. Показывает, что подписи полей не выводятся из схемы автоматически. |
| `ToolsWorkAgainstLiveWarehouseTest › every tool answers the real warehouse` | `analyze_average_check` не уложился в лимит времени ClickHouse (36,4 с при лимите `CLICKHOUSE_MAX_EXECUTION_TIME=30`) на живой витрине. | Производительность на текущем объёме (20 магазинов, ~20 млн строк продаж). |

## Время инструментов на живой витрине (из того же прогона, `analytics:tools-selftest`)

Это замер текущего объёма (20 магазинов). Рост сети в десятки раз делает эти цифры первой точкой деградации.

| Инструмент | Секунд |
|---|---|
| `analyze_underperformance` | 75,9 |
| `inventory_analytics_dead` | 52,2 |
| `basket_analysis` | 38,2 |
| `analyze_average_check` | 36,4 (таймаут, провал) |
| `basket_analysis_exclusive` | 33,0 |
| `basket_analysis_category` | 26,2 |
| `analyze_average_check_category` | 23,0 |
| `inventory_analytics` | 21,3 |
| `inventory_analytics_risk` | 20,2 |
| `inventory_analytics_turnover` | 15,9 |
| `analyze_product_attributes` | 11,3 |
| `data_availability` | 9,6 |
| `get_sales_analytics` | 7,6 |
| остальные | до 5 |

`get_inventory` пропущен: «источник не поднят».
