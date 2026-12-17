# Витрина analytics · 16.12.2026

Снято через EvalWarehouse в режиме readonly=1. Структура из system.tables и system.columns, объёмы из count(), даты из min/max. Все 39 объектов — таблицы MergeTree или ReplacingMergeTree (R), без VIEW и MV. PK задаёт сортировку и не гарантирует уникальность. FK не объявлены. Повторы — число строк сверх uniqExact(tuple(*)) на первых 10 000 строках без сортировки. Это диагностическая проба, списывать повторы как ошибку нельзя.

|Источник|Строк|Поле и диапазон|PK|Повторы|Смысл и зерно|
|---|---:|---|---|---:|---|
|card_payments|1745|date 2026-09-05 … 2026-12-05|date, warehouse|0|Платежи по картам, день и магазин|
|cash_shifts|39819|date 2026-09-05 … 2026-12-09|date, warehouse|0|Кассовые смены по магазинам: номер смены, когда она открыта и закрыта|
|contracts|7415|contract_date 2025-01-01 … 2026-11-18|supplier, ref_key|0|Договоры с контрагентами бухгалтерской базы: срок оплаты в днях (payment_term_days — только там, где срок оплаты установлен, payment_term_set = 1), срок действия, сумма договора и признак «закрыт»|
|cost_history|529846|date 2026-09-01 … 2026-12-01|date, warehouse, sku|0|Себестоимость единицы товара по магазинам: записи регистра себестоимости на начало каждого месяца (1С меняет её раз в месяц)|
|customer_returns|23525|date 2026-09-07 … 2026-12-10|date, warehouse|79|Возвраты товара от покупателей: проведённые документы «Возврат товаров от покупателя» розничной базы, одна строка — позиция документа|
|customer_settlements|3614|date 2026-09-05 … 2026-12-05|date, warehouse|0|Расчёты с клиентами, день, магазин и вид движения|
|dataset_1|1394|—|—|0|Загрузка пользователя|
|delivery_cost|634713|date 2026-09-07 … 2026-12-10|date, warehouse|25|Строка регистра поставки в магазин|
|department_list|0|—|code|0|Справочник подразделений|
|department_list_prev|0|—|code|0|Резервная копия|
|departments (R)|0|—|department, category|0|Подразделение и категория|
|discount_card_sales|198322|date 2026-09-05 … 2026-12-05|date, sku|0|Продажи по дисконтным картам, день и товар|
|etl_runs|5|finished_at 2026-11-16 12:20:19 … 2026-12-10 13:23:17|finished_at|0|Журнал обновления|
|inventory_counts|39480|date 2026-09-05 … 2026-12-05|date, warehouse|0|Инвентаризация товаров: проведённые документы бухгалтерской базы, одна строка — позиция|
|ledger|42560|date 2026-09-05 … 2026-12-09|date, debit_account, credit_account|0|Проводки главной книги бухгалтерской базы 1С, сложенные по дню, паре счетов, организации и подразделению: одна строка — оборот за день между счётом дебета и счётом кредита|
|nomenclature (R)|69671|updated_at 2026-12-10 18:22:17 … 2026-12-10 18:22:17|sku|0|Справочник товаров: артикул, наименование, категория, единица, цена.|
|nomenclature_prev (R)|0|—|sku|0|Резервная копия|
|orders|0|—|order_id, created_at|0|Заказы клиентов: статус, сумма, количество позиций, склад, даты.|
|pending_surplus_shortage|181982|date 2026-09-05 … 2026-12-05|date, warehouse|40|Движение до оформления акта|
|price_history|565734|date 2026-09-05 … 2026-12-05|date, sku, price_type|0|Записи регистра цен номенклатуры: цена товара определённого вида цены с момента записи|
|purchases|652755|date 2026-09-07 … 2026-12-10|date, warehouse, supplier|30|Закупки товара у поставщиков по дням и магазинам (регистр «Закупки» розничной базы 1С): одна строка — товар одного поставщика, пришедший в магазин за день|
|receipts|479314|date 2026-09-07 … 2026-12-12|date, supplier, warehouse|0|Поступления товара от поставщиков: проведённые документы поступления бухгалтерской базы, одна строка — позиция накладной|
|recounts|135946|date 2026-09-07 … 2026-12-10|date, warehouse|0|Пересчёт товаров в магазинах: проведённые документы «Пересчёт товаров», одна строка — позиция|
|sales|20101815|date 2026-09-07 … 2026-12-10|date, sku|2|Строки продаж по дням: выручка, себестоимость, маржа, количество|
|sales_prev|0|—|date, sku|0|Резервная копия|
|stock (R)|170134|period 2026-12-10 … 2026-12-10|sku, warehouse|0|Текущие остатки по артикулам и складам: количество, резерв, цена|
|stock_movements|5418519|date 2026-09-05 … 2026-12-05|date, warehouse, sku|0|Приход и расход товара по дням, магазинам и видам документов (регистр «Товары на складах»): received — пришло на склад, issued — ушло со склада (продажи, списания, перемещения — различаются видом документа)|
|stock_prev (R)|0|—|sku, warehouse|0|Резервная копия|
|stock_surpluses|52359|date 2026-09-07 … 2026-12-10|date, warehouse|14|Оприходование товаров: проведённые документы бухгалтерской базы — излишки и ввод товара без поставщика, одна строка — позиция|
|stores|23|updated_at 2026-12-10 18:22:17 … 2026-12-10 18:22:17|code|0|Магазин или РЦ|
|stores_prev|0|—|code|0|Резервная копия|
|supplier_items|141870|last_receipt_date 2026-09-07 … 2026-12-10|supplier, sku, warehouse|0|Позиция каталога поставщика по складу|
|supplier_orders|847684|date 2026-09-07 … 2026-12-10|date, warehouse, supplier|198|Движение заказа поставщику|
|supplier_payments|773|date 2026-09-07 … 2026-11-30|date, supplier|0|Платёжные документы «Списание с расчётного счёта» бухгалтерской базы со строками по договорам: кому и сколько заплачено, по какому договору и с каким назначением платежа|
|supplier_returns|48655|date 2026-09-07 … 2026-12-10|date, supplier, warehouse|0|Возвраты товара поставщикам: проведённые документы «Возврат поставщику» бухгалтерской базы, одна строка — позиция документа|
|supplier_settlements|457719|date 2026-09-07 … 2026-12-10|date, warehouse, supplier|117|Движения по взаиморасчётам с поставщиками по дням и магазинам (регистр розничной базы)|
|suppliers|11064|—|ref_key|0|Контрагент или группа|
|transfers|48449|date 2026-09-07 … 2026-12-14|date, from_warehouse, to_warehouse|3|Перемещения товара между складами: проведённые документы «Перемещение товаров», одна строка — позиция документа; откуда — from_warehouse, куда — to_warehouse|
|writeoffs|82097|date 2026-09-05 … 2026-12-05|date, warehouse, sku|6|Списания товаров: проведённые документы «Списание товаров» (брак, просрочка, порча, внутренние нужды, ингредиенты кофеен и др.)|

Всего 323 физических поля. Под видимостью понимается наличие поля в AnalyticsSchema и описании DataDictionaryTool. Условное «да» означает возможность отбора или группировки при наличии прав, агрегации доступны только через именованные меры. Специализированные справочники и файлы имеют отдельные пути.

До изменений в каталоге отсутствовали card_payments, customer_settlements, dataset_1, delivery_cost, department_list, department_list_prev, departments, discount_card_sales, etl_runs, nomenclature_prev, pending_surplus_shortage, sales_prev, stock_prev, stores, stores_prev, supplier_items, supplier_orders, suppliers. Каталог также объявляет отсутствующие assortment и current_prices. Пусты orders, departments, department_list и резервные копии. Отсутствие таблицы, физическая пустота и отсутствие продаж в фильтре требуют разных сообщений.

|Источник|Поле и тип|Бизнес-смысл|Виден до|Доступен сейчас|Причина ограничения|Решение|
|---|---|---|---|---|---|---|
|card_payments|date Date|Дата|нет|да|Нет в SQL-каталоге|Включено после проверки|
|card_payments|warehouse String|Склад|нет|да|Нет в SQL-каталоге|Включено после проверки|
|card_payments|sales_amount Float64|Продажи по картам|нет|да|Нет в SQL-каталоге|Включено после проверки|
|card_payments|returns_amount Float64|Возвраты по картам|нет|да|Нет в SQL-каталоге|Включено после проверки|
|card_payments|records UInt32|Записи регистра|нет|да|Нет в SQL-каталоге|Включено после проверки|
|cash_shifts|date Date|Дата смены|да|да|—|Штатная схема|
|cash_shifts|warehouse String|Магазин|да|да|—|Штатная схема|
|cash_shifts|cash_register String|Касса|нет|да|Нет в SQL-каталоге|Включено после проверки|
|cash_shifts|shift_number Float64|Номер смены|да|да|—|Штатная схема|
|cash_shifts|opened_at Nullable(DateTime)|Открыта|да|да|—|Штатная схема|
|cash_shifts|closed_at Nullable(DateTime)|Закрыта|да|да|—|Штатная схема|
|cash_shifts|receipts Float64|Чеки за смену|нет|да|Нет в SQL-каталоге|Включено после проверки|
|cash_shifts|fiscal_documents Float64|Фискальные документы|нет|да|Нет в SQL-каталоге|Включено после проверки|
|cash_shifts|unsent_documents Float64|Неотправленные документы|нет|да|Нет в SQL-каталоге|Включено после проверки|
|contracts|ref_key String|Внутренняя ссылка 1С|нет|нет|Технические данные|Оставить закрытым|
|contracts|supplier String|Контрагент|да|да|—|Штатная схема|
|contracts|name String|Название договора|да|да|—|Штатная схема|
|contracts|number String|Номер договора|да|да|—|Штатная схема|
|contracts|contract_date Nullable(Date)|Дата договора|да|да|—|Штатная схема|
|contracts|valid_until Nullable(Date)|Действует до|да|да|—|Штатная схема|
|contracts|payment_term_set UInt8|Срок оплаты установлен (1 — да)|да|да|—|Штатная схема|
|contracts|payment_term_days Float64|Срок оплаты, дней|да|да|—|Штатная схема|
|contracts|closed UInt8|Договор закрыт (1 — да)|да|да|—|Штатная схема|
|contracts|amount Float64|Сумма договора|да|да|—|Штатная схема|
|cost_history|date Date|Дата записи (начало месяца)|да|да|—|Штатная схема|
|cost_history|warehouse String|Склад|да|да|—|Штатная схема|
|cost_history|sku String|Артикул|да|да|—|Штатная схема|
|cost_history|product_name String|Наименование товара|да|да|—|Штатная схема|
|cost_history|category String|Категория|да|да|—|Штатная схема|
|cost_history|unit_cost Float64|Себестоимость единицы|да|да|—|Штатная схема|
|customer_returns|date Date|Дата возврата|да|да|—|Штатная схема|
|customer_returns|document_id String|Документ возврата|да|да|—|Штатная схема|
|customer_returns|warehouse String|Склад (магазин)|да|да|—|Штатная схема|
|customer_returns|sku String|Артикул|да|да|—|Штатная схема|
|customer_returns|product_name String|Наименование товара|да|да|—|Штатная схема|
|customer_returns|category String|Категория|да|да|—|Штатная схема|
|customer_returns|quantity Float64|Количество|да|да|—|Штатная схема|
|customer_returns|price Float64|Цена строки|нет|да|Нет в SQL-каталоге|Включено после проверки|
|customer_returns|amount Float64|Сумма по строке|да|да|—|Штатная схема|
|customer_settlements|date Date|Дата|нет|да|Нет в SQL-каталоге|Включено после проверки|
|customer_settlements|warehouse String|Склад|нет|да|Нет в SQL-каталоге|Включено после проверки|
|customer_settlements|movement String|Движение|нет|да|Нет в SQL-каталоге|Включено после проверки|
|customer_settlements|amount Float64|Сумма|нет|да|Нет в SQL-каталоге|Включено после проверки|
|customer_settlements|records UInt32|Записи регистра|нет|да|Нет в SQL-каталоге|Включено после проверки|
|dataset_1|data Nullable(Date)|Служебное или пользовательское поле|нет|нет|Личный набор|Только через ActiveSourceResolver|
|dataset_1|magazin Nullable(String)|Служебное или пользовательское поле|нет|нет|Личный набор|Только через ActiveSourceResolver|
|dataset_1|tovar Nullable(String)|Служебное или пользовательское поле|нет|нет|Личный набор|Только через ActiveSourceResolver|
|dataset_1|kategoriya Nullable(String)|Служебное или пользовательское поле|нет|нет|Личный набор|Только через ActiveSourceResolver|
|dataset_1|kolichestvo Nullable(Float64)|Служебное или пользовательское поле|нет|нет|Личный набор|Только через ActiveSourceResolver|
|dataset_1|vyruchka Nullable(Float64)|Служебное или пользовательское поле|нет|нет|Личный набор|Только через ActiveSourceResolver|
|delivery_cost|date Date|Дата|нет|да|Нет в SQL-каталоге|Включено после проверки|
|delivery_cost|warehouse String|Склад|нет|да|Нет в SQL-каталоге|Включено после проверки|
|delivery_cost|source_warehouse String|Склад-источник|нет|да|Нет в SQL-каталоге|Включено после проверки|
|delivery_cost|sku String|Артикул|нет|да|Нет в SQL-каталоге|Включено после проверки|
|delivery_cost|product_name String|Товар|нет|да|Нет в SQL-каталоге|Включено после проверки|
|delivery_cost|category String|Категория|нет|да|Нет в SQL-каталоге|Включено после проверки|
|delivery_cost|quantity Float64|Количество|нет|да|Нет в SQL-каталоге|Включено после проверки|
|delivery_cost|amount Float64|Сумма|нет|да|Нет в SQL-каталоге|Включено после проверки|
|department_list|code String|Код|нет|нет|Специализированный справочник|Отдельно проверить доступ|
|department_list|name String|Имя|нет|нет|Специализированный справочник|Отдельно проверить доступ|
|department_list|ref_key String|Внутренняя ссылка 1С|нет|нет|Технические данные|Оставить закрытым|
|department_list|updated_at DateTime|Обновление|нет|нет|Специализированный справочник|Отдельно проверить доступ|
|department_list_prev|code String|Код|нет|нет|Технические данные|Оставить закрытым|
|department_list_prev|name String|Имя|нет|нет|Технические данные|Оставить закрытым|
|department_list_prev|ref_key String|Внутренняя ссылка 1С|нет|нет|Технические данные|Оставить закрытым|
|department_list_prev|updated_at DateTime|Обновление|нет|нет|Технические данные|Оставить закрытым|
|departments|department String|Отдел|нет|нет|Специализированный справочник|Отдельно проверить доступ|
|departments|category String|Категория|нет|нет|Специализированный справочник|Отдельно проверить доступ|
|departments|skus UInt32|Число SKU|нет|нет|Специализированный справочник|Отдельно проверить доступ|
|departments|updated_at DateTime|Обновление|нет|нет|Специализированный справочник|Отдельно проверить доступ|
|discount_card_sales|date Date|Дата|нет|да|Нет в SQL-каталоге|Включено после проверки|
|discount_card_sales|sku String|Артикул|нет|да|Нет в SQL-каталоге|Включено после проверки|
|discount_card_sales|product_name String|Товар|нет|да|Нет в SQL-каталоге|Включено после проверки|
|discount_card_sales|category String|Категория|нет|да|Нет в SQL-каталоге|Включено после проверки|
|discount_card_sales|quantity Float64|Количество|нет|да|Нет в SQL-каталоге|Включено после проверки|
|discount_card_sales|amount Float64|Сумма|нет|да|Нет в SQL-каталоге|Включено после проверки|
|discount_card_sales|cards UInt32|Карт в строке|нет|да|Нет в SQL-каталоге|Включено после проверки|
|etl_runs|finished_at DateTime|Служебное или пользовательское поле|нет|нет|Технические данные|Оставить закрытым|
|etl_runs|source_base_url String|Служебное или пользовательское поле|нет|нет|Технические данные|Оставить закрытым|
|etl_runs|source_odata_url String|Служебное или пользовательское поле|нет|нет|Технические данные|Оставить закрытым|
|etl_runs|sales_rows UInt64|Служебное или пользовательское поле|нет|нет|Технические данные|Оставить закрытым|
|etl_runs|full_reload UInt8|Служебное или пользовательское поле|нет|нет|Технические данные|Оставить закрытым|
|inventory_counts|date Date|Дата инвентаризации|да|да|—|Штатная схема|
|inventory_counts|document_id String|Документ инвентаризации|да|да|—|Штатная схема|
|inventory_counts|warehouse String|Склад|да|да|—|Штатная схема|
|inventory_counts|sku String|Артикул|да|да|—|Штатная схема|
|inventory_counts|product_name String|Наименование товара|да|да|—|Штатная схема|
|inventory_counts|category String|Категория|да|да|—|Штатная схема|
|inventory_counts|quantity_fact Float64|Количество по факту|да|да|—|Штатная схема|
|inventory_counts|quantity_book Float64|Количество по учёту|да|да|—|Штатная схема|
|inventory_counts|price Float64|Цена строки|нет|да|Нет в SQL-каталоге|Включено после проверки|
|inventory_counts|amount_fact Float64|Сумма по факту|да|да|—|Штатная схема|
|inventory_counts|amount_book Float64|Сумма по учёту|да|да|—|Штатная схема|
|ledger|date Date|Дата оборота|да|да|—|Штатная схема|
|ledger|debit_account String|Счёт дебета (код)|да|да|—|Штатная схема|
|ledger|debit_account_name String|Счёт дебета (код и название)|да|да|—|Штатная схема|
|ledger|credit_account String|Счёт кредита (код)|да|да|—|Штатная схема|
|ledger|credit_account_name String|Счёт кредита (код и название)|да|да|—|Штатная схема|
|ledger|organization String|Организация|да|да|—|Штатная схема|
|ledger|department String|Подразделение|да|да|—|Штатная схема|
|ledger|amount Float64|Сумма оборота|да|да|—|Штатная схема|
|ledger|quantity_debit Float64|Количество по дебету|нет|да|Нет в SQL-каталоге|Включено после проверки|
|ledger|quantity_credit Float64|Количество по кредиту|нет|да|Нет в SQL-каталоге|Включено после проверки|
|ledger|entries UInt32|Проводок в обороте|да|да|—|Штатная схема|
|nomenclature|sku String|Артикул|да|да|—|Штатная схема|
|nomenclature|name String|Наименование|да|да|—|Штатная схема|
|nomenclature|category String|Категория|да|да|—|Штатная схема|
|nomenclature|unit String|Единица измерения|да|да|—|Штатная схема|
|nomenclature|price Float64|Цена|да|да|—|Штатная схема|
|nomenclature|article String|Артикул поставщика|да|да|—|Штатная схема|
|nomenclature|is_active UInt8|Активен (1/0)|да|да|—|Штатная схема|
|nomenclature|updated_at DateTime|Обновлено|да|да|—|Штатная схема|
|nomenclature|ref_key String|Внутренняя ссылка 1С|нет|нет|Технические данные|Оставить закрытым|
|nomenclature|is_folder UInt8|Папка|нет|да|Нет в SQL-каталоге|Включено после проверки|
|nomenclature_prev|sku String|Артикул|нет|нет|Технические данные|Оставить закрытым|
|nomenclature_prev|name String|Имя|нет|нет|Технические данные|Оставить закрытым|
|nomenclature_prev|category String|Категория|нет|нет|Технические данные|Оставить закрытым|
|nomenclature_prev|unit String|Служебное или пользовательское поле|нет|нет|Технические данные|Оставить закрытым|
|nomenclature_prev|price Float64|Цена строки|нет|нет|Технические данные|Оставить закрытым|
|nomenclature_prev|article String|Служебное или пользовательское поле|нет|нет|Технические данные|Оставить закрытым|
|nomenclature_prev|is_active UInt8|Служебное или пользовательское поле|нет|нет|Технические данные|Оставить закрытым|
|nomenclature_prev|updated_at DateTime|Обновление|нет|нет|Технические данные|Оставить закрытым|
|nomenclature_prev|ref_key String|Внутренняя ссылка 1С|нет|нет|Технические данные|Оставить закрытым|
|nomenclature_prev|is_folder UInt8|Папка|нет|нет|Технические данные|Оставить закрытым|
|orders|order_id String|Номер заказа|да|да|—|Штатная схема|
|orders|customer_name String|Клиент|да|да|—|Штатная схема|
|orders|status String|Статус|да|да|—|Штатная схема|
|orders|total_amount Float64|Сумма заказа|да|да|—|Штатная схема|
|orders|items_count UInt32|Позиций в заказе|да|да|—|Штатная схема|
|orders|warehouse String|Склад|да|да|—|Штатная схема|
|orders|created_at DateTime|Создан|да|да|—|Штатная схема|
|orders|updated_at DateTime|Обновлён|да|да|—|Штатная схема|
|pending_surplus_shortage|date Date|Дата|нет|да|Нет в SQL-каталоге|Включено после проверки|
|pending_surplus_shortage|warehouse String|Склад|нет|да|Нет в SQL-каталоге|Включено после проверки|
|pending_surplus_shortage|sku String|Артикул|нет|да|Нет в SQL-каталоге|Включено после проверки|
|pending_surplus_shortage|product_name String|Товар|нет|да|Нет в SQL-каталоге|Включено после проверки|
|pending_surplus_shortage|category String|Категория|нет|да|Нет в SQL-каталоге|Включено после проверки|
|pending_surplus_shortage|movement String|Движение|нет|да|Нет в SQL-каталоге|Включено после проверки|
|pending_surplus_shortage|to_acts Float64|К оформлению актами|нет|да|Нет в SQL-каталоге|Включено после проверки|
|pending_surplus_shortage|to_orders Float64|К оформлению ордерами|нет|да|Нет в SQL-каталоге|Включено после проверки|
|price_history|date Date|Дата записи цены|да|да|—|Штатная схема|
|price_history|changed_at DateTime|Момент записи цены|да|да|—|Штатная схема|
|price_history|price_type String|Вид цены (код, без названия)|да|да|—|Штатная схема|
|price_history|sku String|Артикул|да|да|—|Штатная схема|
|price_history|product_name String|Наименование товара|да|да|—|Штатная схема|
|price_history|category String|Категория|да|да|—|Штатная схема|
|price_history|price Float64|Цена|да|да|—|Штатная схема|
|purchases|date Date|Дата закупки|да|да|—|Штатная схема|
|purchases|warehouse String|Склад (магазин)|да|да|—|Штатная схема|
|purchases|supplier String|Поставщик|да|да|—|Штатная схема|
|purchases|sku String|Артикул|да|да|—|Штатная схема|
|purchases|product_name String|Наименование товара|да|да|—|Штатная схема|
|purchases|category String|Категория|да|да|—|Штатная схема|
|purchases|quantity Float64|Количество|да|да|—|Штатная схема|
|purchases|amount Float64|Сумма закупки|да|да|—|Штатная схема|
|receipts|date Date|Дата поступления|да|да|—|Штатная схема|
|receipts|document_id String|Документ поступления|да|да|—|Штатная схема|
|receipts|warehouse String|Склад получателя|да|да|—|Штатная схема|
|receipts|supplier String|Поставщик|да|да|—|Штатная схема|
|receipts|sku String|Артикул|да|да|—|Штатная схема|
|receipts|product_name String|Наименование товара|да|да|—|Штатная схема|
|receipts|category String|Категория|да|да|—|Штатная схема|
|receipts|quantity Float64|Количество|да|да|—|Штатная схема|
|receipts|price Float64|Цена|да|да|—|Штатная схема|
|receipts|amount Float64|Сумма по строке|да|да|—|Штатная схема|
|receipts|retail_amount Float64|Розничная сумма|нет|да|Нет в SQL-каталоге|Включено после проверки|
|recounts|date Date|Дата пересчёта|да|да|—|Штатная схема|
|recounts|document_id String|Документ пересчёта|да|да|—|Штатная схема|
|recounts|warehouse String|Склад (магазин)|да|да|—|Штатная схема|
|recounts|sku String|Артикул|да|да|—|Штатная схема|
|recounts|product_name String|Наименование товара|да|да|—|Штатная схема|
|recounts|category String|Категория|да|да|—|Штатная схема|
|recounts|quantity_book Float64|Количество по учёту|да|да|—|Штатная схема|
|recounts|quantity_fact Float64|Количество по факту|да|да|—|Штатная схема|
|recounts|amount_book Float64|Сумма по учёту|да|да|—|Штатная схема|
|recounts|amount_fact Float64|Сумма по факту|да|да|—|Штатная схема|
|sales|date Date|Дата продажи|да|да|—|Штатная схема|
|sales|sku String|Артикул|да|да|—|Штатная схема|
|sales|product_name String|Наименование товара|да|да|—|Штатная схема|
|sales|category String|Категория|да|да|—|Штатная схема|
|sales|warehouse String|Склад|да|да|—|Штатная схема|
|sales|quantity Float64|Количество|да|да|—|Штатная схема|
|sales|revenue Float64|Выручка|да|да|—|Штатная схема|
|sales|cost Float64|Себестоимость|да|да|—|Штатная схема|
|sales|margin Float64|Маржа|да|да|—|Штатная схема|
|sales|document_id String|Документ продажи|да|да|—|Штатная схема|
|sales|line_id UInt64|Идентификатор строки|нет|нет|Технические данные|Оставить закрытым|
|sales_prev|date Date|Дата|нет|нет|Технические данные|Оставить закрытым|
|sales_prev|sku String|Артикул|нет|нет|Технические данные|Оставить закрытым|
|sales_prev|product_name String|Товар|нет|нет|Технические данные|Оставить закрытым|
|sales_prev|category String|Категория|нет|нет|Технические данные|Оставить закрытым|
|sales_prev|warehouse String|Склад|нет|нет|Технические данные|Оставить закрытым|
|sales_prev|quantity Float64|Количество|нет|нет|Технические данные|Оставить закрытым|
|sales_prev|revenue Float64|Служебное или пользовательское поле|нет|нет|Технические данные|Оставить закрытым|
|sales_prev|cost Float64|Служебное или пользовательское поле|нет|нет|Технические данные|Оставить закрытым|
|sales_prev|margin Float64|Служебное или пользовательское поле|нет|нет|Технические данные|Оставить закрытым|
|sales_prev|document_id String|Служебное или пользовательское поле|нет|нет|Технические данные|Оставить закрытым|
|sales_prev|line_id UInt64|Идентификатор строки|нет|нет|Технические данные|Оставить закрытым|
|stock|sku String|Артикул|да|да|—|Штатная схема|
|stock|product_name String|Наименование товара|да|да|—|Штатная схема|
|stock|category String|Категория|да|да|—|Штатная схема|
|stock|warehouse String|Склад|да|да|—|Штатная схема|
|stock|quantity Float64|Остаток|да|да|—|Штатная схема|
|stock|reserved Float64|В резерве|да|да|—|Штатная схема|
|stock|price Float64|Цена|да|да|—|Штатная схема|
|stock|updated_at DateTime|Загружено в витрину|да|да|—|Штатная схема|
|stock|line_id UInt64|Идентификатор строки|нет|нет|Технические данные|Оставить закрытым|
|stock|period Nullable(Date)|Дата остатков|да|да|—|Штатная схема|
|stock|unit_cost Float64|Себестоимость единицы (из регистра себестоимости; 0 — не известна)|да|да|—|Штатная схема|
|stock_movements|date Date|Дата движения|да|да|—|Штатная схема|
|stock_movements|warehouse String|Склад|да|да|—|Штатная схема|
|stock_movements|sku String|Артикул|да|да|—|Штатная схема|
|stock_movements|product_name String|Наименование товара|да|да|—|Штатная схема|
|stock_movements|category String|Категория|да|да|—|Штатная схема|
|stock_movements|document_type String|Вид документа движения|да|да|—|Штатная схема|
|stock_movements|received Float64|Пришло|да|да|—|Штатная схема|
|stock_movements|issued Float64|Ушло|да|да|—|Штатная схема|
|stock_movements|lines UInt32|Строк движений в регистре|да|да|—|Штатная схема|
|stock_prev|sku String|Артикул|нет|нет|Технические данные|Оставить закрытым|
|stock_prev|product_name String|Товар|нет|нет|Технические данные|Оставить закрытым|
|stock_prev|category String|Категория|нет|нет|Технические данные|Оставить закрытым|
|stock_prev|warehouse String|Склад|нет|нет|Технические данные|Оставить закрытым|
|stock_prev|quantity Float64|Количество|нет|нет|Технические данные|Оставить закрытым|
|stock_prev|reserved Float64|Служебное или пользовательское поле|нет|нет|Технические данные|Оставить закрытым|
|stock_prev|price Float64|Цена строки|нет|нет|Технические данные|Оставить закрытым|
|stock_prev|updated_at DateTime|Обновление|нет|нет|Технические данные|Оставить закрытым|
|stock_prev|line_id UInt64|Идентификатор строки|нет|нет|Технические данные|Оставить закрытым|
|stock_prev|period Nullable(Date)|Служебное или пользовательское поле|нет|нет|Технические данные|Оставить закрытым|
|stock_surpluses|date Date|Дата оприходования|да|да|—|Штатная схема|
|stock_surpluses|document_id String|Документ оприходования|да|да|—|Штатная схема|
|stock_surpluses|warehouse String|Склад|да|да|—|Штатная схема|
|stock_surpluses|sku String|Артикул|да|да|—|Штатная схема|
|stock_surpluses|product_name String|Наименование товара|да|да|—|Штатная схема|
|stock_surpluses|category String|Категория|да|да|—|Штатная схема|
|stock_surpluses|quantity Float64|Количество|да|да|—|Штатная схема|
|stock_surpluses|price Float64|Цена строки|нет|да|Нет в SQL-каталоге|Включено после проверки|
|stock_surpluses|amount Float64|Сумма по строке|да|да|—|Штатная схема|
|stock_surpluses|retail_amount Float64|Розничная сумма|нет|да|Нет в SQL-каталоге|Включено после проверки|
|stores|code String|Код|нет|нет|Специализированный справочник|Отдельно проверить доступ|
|stores|name String|Имя|нет|нет|Специализированный справочник|Отдельно проверить доступ|
|stores|city String|Город|нет|нет|Специализированный справочник|Отдельно проверить доступ|
|stores|format String|Формат|нет|нет|Специализированный справочник|Отдельно проверить доступ|
|stores|area_m2 Float64|Площадь|нет|нет|Специализированный справочник|Отдельно проверить доступ|
|stores|opened Nullable(Date)|Открытие|нет|нет|Специализированный справочник|Отдельно проверить доступ|
|stores|is_distribution_center UInt8|Признак РЦ|нет|нет|Специализированный справочник|Отдельно проверить доступ|
|stores|updated_at DateTime|Обновление|нет|нет|Специализированный справочник|Отдельно проверить доступ|
|stores|ref_key String|Внутренняя ссылка 1С|нет|нет|Технические данные|Оставить закрытым|
|stores_prev|code String|Код|нет|нет|Технические данные|Оставить закрытым|
|stores_prev|name String|Имя|нет|нет|Технические данные|Оставить закрытым|
|stores_prev|city String|Город|нет|нет|Технические данные|Оставить закрытым|
|stores_prev|format String|Формат|нет|нет|Технические данные|Оставить закрытым|
|stores_prev|area_m2 Float64|Площадь|нет|нет|Технические данные|Оставить закрытым|
|stores_prev|opened Nullable(Date)|Открытие|нет|нет|Технические данные|Оставить закрытым|
|stores_prev|is_distribution_center UInt8|Признак РЦ|нет|нет|Технические данные|Оставить закрытым|
|stores_prev|updated_at DateTime|Обновление|нет|нет|Технические данные|Оставить закрытым|
|stores_prev|ref_key String|Внутренняя ссылка 1С|нет|нет|Технические данные|Оставить закрытым|
|supplier_items|last_receipt_date Date|Последнее поступление|нет|да|Нет в SQL-каталоге|Включено после проверки|
|supplier_items|warehouse String|Склад|нет|да|Нет в SQL-каталоге|Включено после проверки|
|supplier_items|supplier String|Поставщик|нет|да|Нет в SQL-каталоге|Включено после проверки|
|supplier_items|sku String|Артикул|нет|да|Нет в SQL-каталоге|Включено после проверки|
|supplier_items|product_name String|Товар|нет|да|Нет в SQL-каталоге|Включено после проверки|
|supplier_items|category String|Категория|нет|да|Нет в SQL-каталоге|Включено после проверки|
|supplier_items|supplier_article String|Артикул поставщика|нет|да|Нет в SQL-каталоге|Включено после проверки|
|supplier_items|price Float64|Цена строки|нет|да|Нет в SQL-каталоге|Включено после проверки|
|supplier_orders|date Date|Дата|нет|да|Нет в SQL-каталоге|Включено после проверки|
|supplier_orders|warehouse String|Склад|нет|да|Нет в SQL-каталоге|Включено после проверки|
|supplier_orders|supplier String|Поставщик|нет|да|Нет в SQL-каталоге|Включено после проверки|
|supplier_orders|sku String|Артикул|нет|да|Нет в SQL-каталоге|Включено после проверки|
|supplier_orders|product_name String|Товар|нет|да|Нет в SQL-каталоге|Включено после проверки|
|supplier_orders|category String|Категория|нет|да|Нет в SQL-каталоге|Включено после проверки|
|supplier_orders|movement String|Движение|нет|да|Нет в SQL-каталоге|Включено после проверки|
|supplier_orders|quantity Float64|Количество|нет|да|Нет в SQL-каталоге|Включено после проверки|
|supplier_payments|date Date|Дата платежа|да|да|—|Штатная схема|
|supplier_payments|document_id String|Номер платёжного документа|да|да|—|Штатная схема|
|supplier_payments|supplier String|Контрагент|да|да|—|Штатная схема|
|supplier_payments|contract String|Договор|да|да|—|Штатная схема|
|supplier_payments|payment_amount Float64|Сумма платежа|да|да|—|Штатная схема|
|supplier_payments|settlement_amount Float64|Сумма взаиморасчётов|да|да|—|Штатная схема|
|supplier_payments|vat Float64|НДС|да|да|—|Штатная схема|
|supplier_payments|purpose String|Назначение платежа|да|да|—|Штатная схема|
|supplier_returns|date Date|Дата возврата|да|да|—|Штатная схема|
|supplier_returns|document_id String|Документ возврата|да|да|—|Штатная схема|
|supplier_returns|warehouse String|Склад|да|да|—|Штатная схема|
|supplier_returns|supplier String|Поставщик|да|да|—|Штатная схема|
|supplier_returns|sku String|Артикул|да|да|—|Штатная схема|
|supplier_returns|product_name String|Наименование товара|да|да|—|Штатная схема|
|supplier_returns|category String|Категория|да|да|—|Штатная схема|
|supplier_returns|quantity Float64|Количество|да|да|—|Штатная схема|
|supplier_returns|price Float64|Цена строки|нет|да|Нет в SQL-каталоге|Включено после проверки|
|supplier_returns|amount Float64|Сумма по строке|да|да|—|Штатная схема|
|supplier_returns|retail_amount Float64|Розничная сумма|нет|да|Нет в SQL-каталоге|Включено после проверки|
|supplier_settlements|date Date|Дата движения|да|да|—|Штатная схема|
|supplier_settlements|warehouse String|Склад (магазин)|да|да|—|Штатная схема|
|supplier_settlements|supplier String|Поставщик|да|да|—|Штатная схема|
|supplier_settlements|movement String|Вид движения (Расход — начислено, Приход — погашено)|да|да|—|Штатная схема|
|supplier_settlements|amount Float64|Сумма движения|да|да|—|Штатная схема|
|supplier_settlements|to_pay Float64|К оплате в движении|нет|да|Нет в SQL-каталоге|Включено после проверки|
|supplier_settlements|to_receive Float64|К поступлению в движении|нет|да|Нет в SQL-каталоге|Включено после проверки|
|suppliers|ref_key String|Внутренняя ссылка 1С|нет|нет|Технические данные|Оставить закрытым|
|suppliers|code String|Код|нет|нет|Специализированный справочник|Отдельно проверить доступ|
|suppliers|name String|Имя|нет|нет|Специализированный справочник|Отдельно проверить доступ|
|suppliers|is_group UInt8|Признак группы|нет|нет|Специализированный справочник|Отдельно проверить доступ|
|suppliers|is_deleted UInt8|Пометка удаления|нет|нет|Специализированный справочник|Отдельно проверить доступ|
|transfers|date Date|Дата перемещения|да|да|—|Штатная схема|
|transfers|document_id String|Документ перемещения|да|да|—|Штатная схема|
|transfers|from_warehouse String|Склад-отправитель|да|да|—|Штатная схема|
|transfers|to_warehouse String|Склад-получатель|да|да|—|Штатная схема|
|transfers|sku String|Артикул|да|да|—|Штатная схема|
|transfers|product_name String|Наименование товара|да|да|—|Штатная схема|
|transfers|category String|Категория|да|да|—|Штатная схема|
|transfers|quantity Float64|Количество|да|да|—|Штатная схема|
|transfers|price Float64|Цена строки|нет|да|Нет в SQL-каталоге|Включено после проверки|
|transfers|amount Float64|Сумма по строке|да|да|—|Штатная схема|
|writeoffs|date Date|Дата списания|да|да|—|Штатная схема|
|writeoffs|document_id String|Документ списания|да|да|—|Штатная схема|
|writeoffs|warehouse String|Склад|да|да|—|Штатная схема|
|writeoffs|sku String|Артикул|да|да|—|Штатная схема|
|writeoffs|product_name String|Наименование товара|да|да|—|Штатная схема|
|writeoffs|category String|Категория|да|да|—|Штатная схема|
|writeoffs|operation String|Вид списания|да|да|—|Штатная схема|
|writeoffs|reason String|Основание списания (текст из документа, чаще пустое)|да|да|—|Штатная схема|
|writeoffs|quantity Float64|Количество|да|да|—|Штатная схема|
|writeoffs|amount Float64|Сумма списания|да|да|—|Штатная схема|

## Связи и качество

В sales 3 519 395 уникальных document_id, пустых идентификаторов нет. Чек объединяет позиции. Для пересечения категорий группировать по документу до подсчёта. sku соответствует nomenclature.sku (69 671 из 69 671 уникальны). Не соединять факты напрямую по sku. Сначала агрегировать к общему зерну. У suppliers 11 053 уникальных имени на 11 064 строки. Имя не является уникальным ключом. warehouse и направления сопоставляются с stores.name. У всех 23 магазинов пусты city и format, opened равен NULL. Территорию из вывески выводить нельзя.
В cash_shifts обе даты смены заполнены. В contracts отсутствуют 7 382 contract_date и все 7 415 valid_until, closed=1 не найден. В stock нет пустых period, 3 405 отрицательных количеств. В sales 771 571 строка с нулевой себестоимостью. Currency::connected() вернул null. Денежные значения в единицах источника. Натуральные количества смешивают штучный и весовой товар. Продажи и возвраты хранятся раздельно. Поле статуса заказа не подтверждает статус продажи. Для части документов SqlServerSupplyLoader берёт проведённые строки, для регистров активные. Отмены, скидки и чистую прибыль из этого не выводим.
Загрузка — команды mart:sync/refresh и ETL поставок, смена таблиц через промежуточные наборы. Последний finished_at 10.12.2026 не характеризует все таблицы. Возраст оценивать по каждому календарю. Продажи за 10 декабря неполные. Права и потери при передаче описаны в [пути запроса](pipeline.md).

## Контрольный снимок перед повторным циклом

16 декабря в режиме только чтения повторно проверены system.tables, system.columns, календарь sales и audit:coverage. Найдены 34 MergeTree и 5 ReplacingMergeTree, 323 столбца, из них 14 допускают NULL. В продажах 20 101 815 строк за 95 разных дней с 7 сентября по 10 декабря. Часовой пояс ClickHouse — Asia/Qyzylorda. Последний день может быть неполным.

В текущей схеме объявлены 242 физических поля. Все остальные отнесены к отдельным источникам или служебным полям по правилам WarehouseCoverage. Совпадение классификации не подтверждает назначение каждого поля. Отсутствуют физические таблицы assortment и current_prices. Использование подменяющих их данных требует отдельно подтверждённого правила. Приняты 137 выражений при проверке типов без чтения строк. По 28 источникам для пяти ролей не выявлены расхождения предикатов. Запреты для ограниченных ролей сохранены.


### Сверка типов и границ суток

Для cash_shifts.opened_at и cash_shifts.closed_at каталог уточнён с date до datetime по Nullable(DateTime). Фильтр календарного дня использует toDate и охватывает время после полуночи. Проверка audit:coverage --compile --roles обнаруживает новые колонки в известных справочниках, архивах и новые поля-идентификаторы вне утверждённого списка. На текущем снимке из 323 полей расхождений типов среди 242 прямых полей было 2, осталось 0. Проверка в целом по-прежнему не пройдена из-за отсутствия двух таблиц. Разрешения ролей не менялись.


Контроль границ на данных 1 ноября 2026 года дал для opened_at 0 → 395 совпадений и для closed_at 0 → 400. Проверочный запрос сравнивает точное равенство полуночи и календарный день по часовому поясу столбца.

```sql
SELECT countIf(opened_at='2026-11-01') AS old_opened,
       countIf(toDate(opened_at)='2026-11-01') AS corrected_opened,
       countIf(closed_at='2026-11-01') AS old_closed,
       countIf(toDate(closed_at)='2026-11-01') AS corrected_closed
FROM cash_shifts
```


Повторная проверка 17 декабря на исходной версии 7b081a0 дала те же 39 источников и 323 поля, 242 из них в общем каталоге, без расхождений типов. Для проверки последовательности уточнений используются продажи с фактическим значением warehouse в двух полных месяцах. Изменений прав и схемы нет.


Дополнительная сверка продаж 17 декабря по параметру --breakdowns использует последний законченный календарный месяц перед последней датой витрины. Недельные результаты по магазинам сопоставлены с независимым запросом, который сначала суммирует строки документа, затем вычисляет оборот, маржу и среднее на чек. У 120 строк совпали обе группировки и все 360 значений. Бизнес-определение идентификатора чека за пределами витрины эта проверка не устанавливает.