# Прогресс: Агент №2, Фаза 2, волна 2

Обновляется после каждого подпункта. Если лимит кончится — здесь видно, где остановился.

## Пакет A. Права по магазинам (D-005, контракты C2 и C8) — ГОТОВ

**Что сделано**

- `app/Services/Authorization/AccessScope.php` — неизменяемая область `{categories, stores, hash}`: `forUser`, `forCurrentRequest`, `run`, `runFor`, `andCondition(table)`, `condition(table)`, `assertScoped(query)`, `equals`. Магазины пользователя — раскрытие строк `user_store_scopes` через иерархию; нет строк / нет таблицы / роль `admin` / строка `network` — `stores = null` (поведение прежнее).
- `app/Services/Authorization/StoreScope.php` — то же, что `CategoryScope`, для магазинов: случайная метка в SQL, пересечение при вложении, `filter`, `allows`, `fingerprint`.
- Единственная точка применения — `QueryCompiler::compileWhere`; перед отправкой `ClickHouseService::readQuery` вызывает `AccessScope::assertScoped` (категории и магазины). Таблица без столбца магазина: справочник сетевого уровня (`nomenclature`, `price_history`, `current_prices`) разрешён, остальные (`ledger`, `contracts`, `supplier_payments`) закрыты; `transfers` требует оба столбца (`from_warehouse`, `to_warehouse`). Всё это — в `config/semantic-layer.php → access`.
- Иерархия (`app/Services/Analytics/StoreHierarchy.php`, `config/semantic-layer.php → dimensions.store`): справочник `stores` витрины; город — из справочника, а если пуст — из названия по `city_from_name`; поверх — `overrides`, `regions`, `groups`. Новый магазин города попадает в его уровень без правок кода; недостающие признаки — группа «не задан».
- Миграция `database/migrations/2026_12_14_100000_create_user_store_scopes_table.php` — только файл, к реальной БД и QA-схеме НЕ применена. Модель `UserStoreScope`, фабрика (`city()`, `forStore()`, `region()`, `group()`, `network()`), `User::storeScopes()`.
- Справочники и кэши по области: `ClickHouseAssortment` (кэш по хэшу области, список складов фильтруется), `ClickHouseStores::stores()` (фильтр; `allStores()` — для иерархии), `FilterValueResolver` (ключ кэша с хэшем, сырые запросы с условием области), `ClosestProducts`, окна детализации `ProductStoreBreakdown` / `StoreShortageBreakdown` / `StoreDeadStockBreakdown` (применяют `AccessScope::forCurrentRequest()` сами, кто бы ни вызвал), `Provenance::scope()` (`stores_count`, `scope_hash`).
- `BaseTool::authorized`: инструмент аналитики/номенклатуры/склада, не умеющий условия по магазину (`enforcesStoreScope() = false`), закрыт ограниченному по магазинам пользователю; `PivotQueryTool` открыт (его запросы идут через компилятор).
- `ConversationExportService`: получатель с ограничением по магазинам не получает диалог отправителя, у которого магазинов больше или вся сеть (DATA-006).

**Найдено и исправлено попутно (утечка):** `FilterValueResolver::storeInDirectory` отдавал ограниченному пользователю чужой магазин из полного справочника `stores` («есть, но без строк» с каноническим написанием). Теперь магазин вне области для него не существует. Тест различает: без исправления падает (проверено подменой).

**Тесты:** `tests/Feature/StoreHierarchyTest.php` (13), `tests/Feature/AccessScopeStoresTest.php` (38), поддержка `tests/Support/FakeAllStores.php`. Покрыто: пользователь с городом видит только магазины города; новый магазин в городе расширяет доступ без правок кода; повторный вопрос, другой пользователь, тёплый кэш и окна детализации не дают чужого; обход компилятора, чужая метка, подзапрос без условия, закрытые таблицы без столбца магазина, `transfers`; передача диалога (DATA-006, в том числе рост города отправителя).

**Живая проверка (SELECT, справочник `stores`, 23 записи):** город выводится из названия у 5 магазинов (Исфара 2, Истаравшан 1, Душанбе 2), у 18 — «не задан»; регионов, групп, форматов в данных нет. Пользователю с городом, которого справочник не знает, доступно `[]` — запрос не выполняется (fail-closed). Чтобы дать доступ по остальным городам, компании нужно заполнить `overrides` / `regions` в `config/semantic-layer.php`.

**Не сделано / ограничения**

- Ничего не пишет в `user_store_scopes`: нет админ-интерфейса (зона координатора/№3).
- `InventoryAnalyticsTool`, `InventoryTool`, `NomenclatureTool` закрыты ограниченному по магазинам пользователю, пока не научатся условию по магазину.
- Точки зоны №1 (`AgentService` — `CategoryScope::run(CategoryScope::forUser(...))` и сырой SQL `AbsentProductCheck`) считают только категории — предложения в BUGS.md.
- Контроллеры детализации (зона координатора/№3) должны вызывать `$tool->authorized($user)`.

## Пакет B. Реестр проверок данных (DATA-012/017/018, C4, C7) — ГОТОВ

**Что сделано**

- Реестр — `config/semantic-layer.php → checks`: у каждой проверки `severity` (`blocks_conclusion` / `warns`), пороги, список внутренних поставщиков и готовая фраза оговорки на ru/tg/en (P-NLP-02; таджикские фразы просят проверки носителем). API слоя: `SemanticLayer::check/checkSetting/checkBlocksConclusion/checksFor/caveatText`.
- `app/Services/Analytics/DataChecks.php` — вычислитель: `zero_cost`, `virtual_stock`, `negative_stock`, `internal_suppliers`, `new_store`; запись `{id, status pass|warn|fail, handled excluded|flagged|none, detail, affects, severity, blocks_conclusion, facts}`. Проверка читает те же строки, что запрос (`compileWhere`): область доступа действует и на неё. Недоступный источник — `warn` «проверка не проведена», а не молчание.
- C7: `fail` у проверки `blocks_conclusion` — `data.conclusion_is_fact = false`, вывод начинается с «Вывод не подтверждён данными…», в `answer_guidance` — запрет подавать как факт и строить рекомендации; в `provenance.conclusion_blocked_by` — идентификаторы.
- `provenance.checks[]` дополняется проверками после `partial_last_day` (порядок прежний); `provenance.metrics[].caveat_texts` — фразы оговорок.
- DATA-012: остатки по умолчанию читаются БЕЗ условных слоёв 1С (производный отбор `virtual_stock_layer = 0`, порог и список настоящих партий — `chat.virtual_stock`); исключённое названо проверкой `virtual_stock` (`handled=excluded`). «Вместе с ними» — `include_virtual_stock`, «только они» — отбор `virtual_stock_layer = 1`. Подзапрос правила несёт область доступа.
- DATA-017: ответ про маржу называет долю выручки без себестоимости и маржу по строкам с известной себестоимостью (порог строки `cost_ratio`, оговорка от `warn_share`, не-факт от `fail_share`).
- DATA-018: список внутренних поставщиков перенесён из кода (`PivotQueryTool`) в слой; проверка называет их долю в закупках.
- Тесты: `tests/Feature/DataChecksTest.php` (33).

**Живая проверка (SELECT, витрина по 12-10)**

| Вопрос | До | После |
|---|---|---|
| Стоимость остатка, сеть | 829 503 371,62 (76,7 % — условные слои; `fail`, не факт) | 192 944 647,52 с раскрытием «исключено 1144 строки, 13,5 млн ед., 636,6 млн» |
| Маржа за 30 дней | без оговорки | «себестоимость не заведена в 343 079 из 6 420 853 строк — 11,6 % выручки; по строкам с известной себестоимостью маржа 16,3 %» |
| Отрицательные остатки | молча в сумме | 3405 строк (−198 829 ед.) названы |
| Закупки, внутренний РЦ | в тексте код | «Амид РЦ» 5,57 млн (1,9 %), перемещение, не внешняя закупка |
| Выручка по магазинам, 90 дней | без пометки | 4 магазина открыты меньше 90 дней назад (первые продажи 16.09–03.10) |

**Что остаётся компании:** в данных есть другие контрагенты со словом «Амид» («Амид РЦ (ФРОВ)», «Амид- Исфара ФРОВ (РЦ)», «Лидер … Амид», «Амид-Фуд …») — относить ли их к внутренним, решает компания (`checks.internal_suppliers.names`); сверка закупок с поступлениями и расчётами пока только в виде допуска `reconciliation_tolerance` (проверка не вычисляется).

## Мелкое по запросу Агента №1 (P-NLP-02) — ГОТОВО

`config/semantic-layer.php → absent.discounts.match`: узнаются «сколько скидок», «общие скидки», «скидки были/действовали/предоставлялись»; «товары со скидкой» и «акционные товары» не срабатывают (`SemanticLayerTest`, 46 тестов). Тексты оговорок по языкам — в реестре проверок (см. пакет B). P-NLP-01 (отрицательный отбор по началу слова в `QueryCompiler`) и P-NLP-03 (половины месяца в `PeriodResolver`) в этой очереди не брались.

## Тесты, обновлённые из-за изменений поведения

- `tests/Feature/ThirtyQuestionFixesTest.php::a member of the ranking without a stock row is named`: подставная витрина отличала запрос рейтинга продаж по подстроке «sales», а запрос остатков теперь тоже называет продажи (подзапрос правила условного слоя 1С по умолчанию). Различие уточнено: рейтинг — запрос без `analytics.stock`. Проверка не ослаблена.
- Остальное из затронутых наборов не менялось.

## Прогоны (только затронутые наборы, 162 файла тестов, без живых)

- Пакет A, до пакета B: 1427 passed / 2 failed / 4 skipped; 2 падения — `SupplierGroupAnswersTest` (W2-REG-1, зона №1, падает и отдельно).
- После пакета B: вторая половина набора (82 файла) — 1981 passed; первая (80 файлов) — 1142 passed, падают только 2 теста W2-REG-1.
- Новые: `StoreHierarchyTest` 13, `AccessScopeStoresTest` 38, `DataChecksTest` 33; `SemanticLayerTest` 46.