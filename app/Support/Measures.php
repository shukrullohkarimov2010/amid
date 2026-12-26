<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\SemanticLayer;

/**
 * Что в строке данных является величиной и что из этого можно складывать.
 *
 * Определение одно на всё приложение намеренно. Такие правила уже дважды
 * жили в двух копиях — шаблон чисел в извлечении и в проверке происхождения,
 * — и копии разошлись при первой же правке: одна перестала принимать артикул
 * за число, вторая продолжала, и верные ответы блокировались по-прежнему.
 */
final class Measures
{
    /**
     * Поля, опознающие строку. Складывать их бессмысленно, а артикул из
     * одних цифр дал бы правдоподобную сумму, которая ничего не значит.
     */
    public const IDENTIFIERS = [
        'id', 'sku', 'code', 'article', 'name', 'date',
        'department', 'warehouse', 'category', 'unit', 'status',
    ];

    /**
     * Величины, которые не накапливаются.
     *
     * Сумма цен по ассортименту растёт от одного лишь добавления товара в
     * справочник — это не деньги и вообще не величина. Сумма флагов и
     * процентов бессмысленна ровно так же. Показывать такое рядом с
     * настоящей выручкой нельзя: читается как деньги.
     */
    public const NOT_ADDITIVE = [
        'price', 'unit_cost', 'avg_price', 'margin_percent', 'share_percent', 'share_of_whole_percent', 'max_order',
        'is_active', 'active', 'rank', 'position', 'warehouse_count',
        'average_unit_cost', 'min_unit_cost', 'max_unit_cost', 'average_price', 'min_price', 'max_price',
    ];

    /**
     * Денежные поля.
     *
     * Список тот же, по которому график разводит деньги и штуки на разные
     * оси, — и он обязан быть один: подпись «181 683 901,31» без знака рубля
     * читается как количество, а «₽» у количества — как деньги. Вторая копия
     * этого списка разошлась бы с первой при добавлении первого же
     * показателя.
     */
    public const MONEY = [
        'price', 'unit_cost', 'avg_price', 'revenue', 'cost', 'profit', 'margin', 'amount',
        'stock_value', 'dead_stock_value', 'sold_revenue', 'average_check',
        'median_check', 'average_check_with', 'average_check_without', 'uplift', 'check_from', 'check_to',
        'min_price', 'max_price', 'max_order',
        'writeoff_amount', 'average_unit_cost', 'min_unit_cost', 'max_unit_cost',
        // Закупки, поступления, возвраты, расчёты с поставщиками, перемещения, пересчёты: без них сумма на графике шла без валюты, как количество.
        'purchase_amount', 'receipt_amount', 'supplier_return_amount', 'customer_return_amount', 'transfer_amount',
        'accrued_amount', 'repaid_amount', 'debt_change', 'amount_book', 'amount_fact', 'amount_difference', 'shortage_amount', 'surplus_amount',
        // Главная книга, оплаты контрагентам и договоры.
        'ledger_amount', 'ledger_revenue', 'ledger_cost_of_sales', 'ledger_gross_profit', 'payment_amount', 'settlement_amount', 'vat', 'paid_amount', 'paid_vat', 'contracts_amount',
        // Денежные показатели регистров поставок, карт и расчётов (единица в схеме — валюта).
        'to_pay', 'to_receive', 'retail_amount', 'sales_amount', 'returns_amount', 'incoming_amount', 'outgoing_amount', 'delivery_amount', 'discount_sales',
    ];

    /**
     * Русские подписи полей — один список на всё приложение.
     *
     * Копий было три: этот словарь в сборщике виджетов, `RU` в ai-widgets.js
     * и `RU_LABELS` в ai-chart.js. Они разошлись ровно так, как расходятся
     * копии: на живом ответе ABC/XYZ в легенде стояло «Выручка», а рядом —
     * «rank», «periods_with_sales», «periods_total», «variation_percent»,
     * и первая колонка таблицы называлась «item». Латиница посреди русской
     * панели читается как сбой, а не как название показателя.
     *
     * Поэтому подписывает поля сервер, а клиент только показывает готовое.
     * Полнота списка стережётся тестом: каждое поле витрины обязано иметь
     * здесь подпись, иначе новый показатель молча уедет на экран латиницей.
     *
     * @var array<string, string>
     */
    public const TITLES = [
        // --- Столбцы витрины ---------------------------------------------
        'date' => 'Дата',
        // Шаг ряда по времени приходит колонкой с таким именем; без подписи заголовок столбца выходил латиницей («month»).
        'month' => 'Месяц',
        'week' => 'Неделя',
        'day' => 'День',
        'hour' => 'Час',
        'quarter' => 'Квартал',
        'sku' => 'Артикул',
        'product_name' => 'Наименование товара',
        'name' => 'Наименование',
        'category' => 'Категория',
        // В схеме витрины поле называется «Склад» — так его зовёт 1С.
        // На экране стоит «Магазин»: сеть розничная, и заголовок панели
        // рядом говорит «По магазинам».
        'warehouse' => 'Магазин',
        'department' => 'Отдел',
        'document_id' => 'Документ',
        'unit' => 'Единица',
        'article' => 'Артикул поставщика',
        'is_active' => 'Активен',
        'status' => 'Статус',
        'updated_at' => 'Обновлено',
        // --- Справочник магазинов ----------------------------------------
        'area_m2' => 'Площадь, м²',
        'total_area_m2' => 'Общая площадь, м²',
        'average_area_m2' => 'Средняя площадь, м²',
        'revenue_per_m2' => 'Выручка на м²',
        'cities_count' => 'Городов',
        'stores' => 'Магазинов',
        'categories_count' => 'Категорий',
        'stockout_risk_stores' => 'Магазинов с нехваткой',
        'is_distribution_center' => 'Распределительный центр',
        'period' => 'Дата',
        'created_at' => 'Создан',

        // --- Показатели продаж и запасов ---------------------------------
        'quantity' => 'Количество',
        'revenue' => 'Выручка',
        'cost' => 'Себестоимость',
        'profit' => 'Прибыль',
        'margin' => 'Маржа',
        'margin_percent' => 'Рентабельность',
        'price' => 'Цена',
        'unit_cost' => 'Себестоимость ед.',
        'avg_price' => 'Средняя цена',
        'average_price' => 'Средняя цена',
        'average_line_price' => 'Средняя цена по строкам продажи',
        // Списания, история себестоимости и цен, движения по складам.
        'operation' => 'Вид списания',
        'reason' => 'Основание',
        'writeoff_amount' => 'Сумма списания',
        'documents_count' => 'Документов',
        'average_unit_cost' => 'Средняя себестоимость ед.',
        'min_unit_cost' => 'Самая низкая себестоимость ед.',
        'max_unit_cost' => 'Самая высокая себестоимость ед.',
        'changed_at' => 'Дата изменения',
        'price_type' => 'Вид цены',
        'price_records' => 'Записей о цене',
        'document_type' => 'Вид документа',
        'received' => 'Поступило',
        'issued' => 'Выбыло',
        'lines' => 'Строк движения',
        'net_movement' => 'Чистое движение',
        'markup_percent' => 'Наценка',
        // Поля разбора изменения цен. Без подписей их имена попадали
        // в шапку таблицы ответа как есть: «| price_before | price_now |».
        'price_before' => 'Цена было',
        'price_now' => 'Цена стало',
        'difference_from_leader' => 'Отставание от лидера',
        'revenue_per_customer' => 'Выручка на клиента',
        'price_change' => 'Изменение цены',
        'price_change_percent' => 'Изменение цены, %',
        'quantity_now' => 'Продано',
        // Края разброса цен: считаются по всей выборке, поэтому обрыв
        // перечня их не искажает.
        'min_price' => 'Самая низкая цена',
        'max_price' => 'Самая высокая цена',
        'orders_count' => 'Чеков',
        'max_order' => 'Самый крупный заказ',
        'active_months' => 'Месяцев с заказами',
        'average_check' => 'Средний чек',
        'check_total' => 'Сумма чека',
        'sku_count' => 'Артикулов',
        'warehouse_count' => 'Складов',
        // Сколько различных дней сложено в строку. Стоит рядом с итогом
        // в разрезе по дням недели: строки там собраны из разного числа
        // дней, и без этой подписи неравные выборки сравнивались молча.
        'days_count' => 'Дней в периоде',
        'total_stock' => 'Остаток',
        'available_stock' => 'Доступно',
        'reserved_stock' => 'Резерв',
        'in_transit' => 'В пути',
        'stock' => 'Остаток',
        'total_available' => 'Доступно',
        'total_quantity' => 'Количество',
        'total_found' => 'Найдено',
        'returned' => 'Показано',
        'products' => 'Товаров',
        'total_skus' => 'Позиций',
        // Имена полей приходят из 1С как есть, и непереведённое поле
        // выводится латиницей посреди русского ответа — так в заголовках
        // карточек и оказались «reserved» и «available».
        'reserved' => 'Резерв',
        'available' => 'Доступно',
        'in_stock' => 'В наличии',
        'out_of_stock' => 'Закончилось',
        'value' => 'Значение',

        // --- Заказы -------------------------------------------------------
        'order_id' => 'Заказ',
        'customer_name' => 'Покупатель',
        'customers_count' => 'Покупателей',
        'total_amount' => 'Сумма',
        'items_count' => 'Позиций в заказе',
        'average_order' => 'Средний заказ',

        // --- Разбор свойств ------------------------------------------------
        // На живом ответе они стояли на графике латиницей —
        // «values_count», «recognized_skus», «coverage_percent».
        'values_count' => 'Значений признака',
        'recognized_skus' => 'Распознано товаров',
        'coverage_percent' => 'Покрытие',
        'sku_coverage_percent' => 'Покрытие по товарам',
        'min_coverage_percent' => 'Минимальное покрытие',
        'explains_percent' => 'Объясняет разброс',
        'explains_percent_uncorrected' => 'Объясняет разброс (без поправки)',

        // --- Аналитика запасов ---------------------------------------------
        // Без перевода они уходили в заголовок как есть: «По товарам ·
        // stock_quantity, Резерв, Доступно, sold_quantity,
        // average_daily_sales» — латиница посреди русской панели, причём
        // именно в той строке, которую читают первой.
        'stock_quantity' => 'Остаток',
        'sold_quantity' => 'Продано',
        'sold_revenue' => 'Продано на сумму',
        'average_daily_sales' => 'Продажи в день',
        'days_of_supply' => 'Хватит дней',
        'days_of_stock' => 'Хватит дней',
        'turnover_ratio' => 'Оборачиваемость',
        'dead_stock' => 'Неликвид',
        'dead_stock_value' => 'Замороженные деньги',
        'stockout_risk' => 'Риск нехватки',
        'positions' => 'Позиций',
        'total_reserved' => 'Резерв',
        'stock_value' => 'Стоимость запаса',
        'in_stock_positions' => 'В наличии',
        'out_of_stock_positions' => 'Закончилось',
        // Нехватка по магазинам: пары «товар × магазин», где товар в магазине продаётся.
        'sold_out_positions' => 'Закончилось',
        'stockout_risk_positions' => 'Скоро закончится',
        'shortage_positions' => 'Не хватает всего',
        'zero_stock_articles' => 'Артикулов без остатка по сети',
        // Залежавшееся по складам: позиция — пара «артикул × склад».
        'dead_stock_positions' => 'Залежавшихся позиций',
        'dead_stock_quantity' => 'Остаток, ед.',

        // --- ABC/XYZ --------------------------------------------------------
        // Весь этот блок и был тем, что пользователь увидел латиницей.
        'item' => 'Позиция',
        'rank' => 'Место',
        'share_percent' => 'Доля',
        // Нейтрально: в разрезе по магазинам это доля от всех продаж магазина, без разреза — от всех продаж сети.
        'share_of_whole_percent' => 'Доля от всех продаж, %',
        'cumulative_share_percent' => 'Доля нарастающим итогом',
        'abc_group' => 'Группа ABC',
        'xyz_group' => 'Группа XYZ',
        'group' => 'Группа',
        'periods_with_sales' => 'Периодов с продажами',
        'periods_total' => 'Периодов всего',
        'variation_percent' => 'Разброс продаж',

        // --- Недобор и замер рекомендаций ------------------------------------
        'fact' => 'Факт',
        'expected' => 'Ожидание',
        'shortfall' => 'Недобор',
        'above_expectation' => 'Выше ожидания',
        'weak_months' => 'Слабых месяцев',
        'stock_to_sales' => 'Запас к продажам',
        // Поля разборов свойств и клиентской базы: без подписи уходили на экран латиницей.
        'skus' => 'Товаров',
        // Анализ среднего чека, динамика и разбор свойств.
        'baskets' => 'Чеков',
        'median_check' => 'Медианный чек',
        'items_per_check' => 'Позиций в чеке',
        'check_from' => 'Чек от',
        'check_to' => 'Чек до',
        'revenue_share_percent' => 'Доля выручки, %',
        'baskets_with' => 'Чеков с категорией',
        'basket_share_percent' => 'Доля чеков, %',
        'average_check_with' => 'Средний чек с категорией',
        'average_check_without' => 'Средний чек без категории',
        'uplift' => 'Прибавка к чеку',
        'change_absolute' => 'Изменение',
        'average_per_sku' => 'В среднем на товар',
        'year' => 'Год',
        'count' => 'Позиций',
        'returned_share_percent' => 'Вернулись, % клиентов',
        'churned_share_percent' => 'Ушли, % клиентов',
        'dead_stock_share_percent' => 'Неликвид по сети, % запаса',
        'dead_stock_store_share_percent' => 'Залежалось в магазинах, % запаса магазинов',
        'dead_stock_store_value' => 'Залежалось в магазинах, ₽',
        'dead_stock_store_pairs' => 'Пар «товар — магазин» без продаж',
        'total' => 'Итого',
        'orders' => 'Заказов',
        'amount' => 'Сумма',
        // Закупки, поступления, возвраты, расчёты с поставщиками, перемещения и пересчёты.
        'supplier' => 'Поставщик',
        'suppliers_count' => 'Поставщиков',
        'purchase_amount' => 'Сумма закупки',
        'receipt_amount' => 'Сумма поступления',
        'supplier_return_amount' => 'Сумма возврата поставщикам',
        'customer_return_amount' => 'Сумма возврата от покупателей',
        'movement' => 'Вид движения',
        'accrued_amount' => 'Начислено поставщикам',
        'repaid_amount' => 'Погашено поставщикам',
        'debt_change' => 'Изменение долга',
        'from_warehouse' => 'Склад-отправитель',
        'to_warehouse' => 'Склад-получатель',
        'transfer_amount' => 'Сумма перемещения',
        'quantity_book' => 'Количество по учёту',
        'quantity_fact' => 'Количество по факту',
        'amount_book' => 'Сумма по учёту',
        'amount_fact' => 'Сумма по факту',
        'amount_difference' => 'Разница факт минус учёт',
        'quantity_difference' => 'Разница по количеству',
        'shortage_amount' => 'Недостача',
        'surplus_amount' => 'Излишек',
        // Главная книга, оплаты контрагентам, договоры, кассовые смены, ассортимент и действующие цены.
        'debit_account' => 'Счёт дебета',
        'debit_account_name' => 'Название счёта дебета',
        'credit_account' => 'Счёт кредита',
        'credit_account_name' => 'Название счёта кредита',
        'organization' => 'Организация',
        'quantity_debit' => 'Количество по дебету',
        'quantity_credit' => 'Количество по кредиту',
        'entries' => 'Проводок',
        'ledger_amount' => 'Сумма проводок',
        'ledger_revenue' => 'Выручка по проводкам',
        'ledger_cost_of_sales' => 'Себестоимость по проводкам',
        'ledger_gross_profit' => 'Валовая прибыль по проводкам',
        'ledger_entries' => 'Количество проводок',
        'contract' => 'Договор',
        'payment_amount' => 'Сумма платежа',
        'settlement_amount' => 'Сумма взаиморасчётов',
        'vat' => 'НДС',
        'purpose' => 'Назначение платежа',
        'paid_amount' => 'Сумма оплат',
        'paid_vat' => 'НДС в оплатах',
        'number' => 'Номер',
        'contract_date' => 'Дата договора',
        'valid_until' => 'Действует до',
        'payment_term_set' => 'Срок оплаты установлен',
        'payment_term_days' => 'Срок оплаты, дней',
        'closed' => 'Закрыт',
        'contracts_count' => 'Договоров',
        'avg_payment_term_days' => 'Средний срок оплаты, дней',
        'terms_set_count' => 'Договоров со сроком оплаты',
        'contracts_amount' => 'Сумма договоров',
        'cash_register' => 'Касса',
        'shift_number' => 'Номер смены',
        'opened_at' => 'Открыта',
        'closed_at' => 'Закрыта',
        'receipts' => 'Чеков за смену',
        'fiscal_documents' => 'Фискальных документов',
        'unsent_documents' => 'Не передано оператору',
        'shifts_count' => 'Смен',
        'receipts_count' => 'Чеков по сменам',
        'unsent_documents_count' => 'Не передано оператору фискальных данных',
        'avg_shift_hours' => 'Средняя длительность смены, ч',
        'purchases_allowed' => 'Закупка разрешена',
        'sales_allowed' => 'Продажа разрешена',
        'assortment_positions' => 'Товаров в ассортименте',
        'sales_allowed_positions' => 'Товаров, разрешённых к продаже',
        'pricing_object' => 'Объект ценообразования',
        'prices_count' => 'Установленных цен',
        'z_score' => 'Отклонение, σ',
        'deviation_absolute' => 'Отклонение',
        'deviation_percent' => 'Отклонение, %',
        'silent_days' => 'Дней без покупок',
        'average_gap_days' => 'Обычный интервал, дн.',
        'months_with_sales' => 'Месяцев с продажами',
        'network_price' => 'Цена по сети',
        'cause' => 'Причина',
        'action' => 'Действие',
        'evidence' => 'Обоснование',
        'verdict' => 'Итог',
        'window_days' => 'Дней в окне',
        'days_since' => 'Дней после совета',
        'change' => 'Изменение недобора',
        // Процент изменения приходит и от динамики/разбора изменения (выручка, остаток), и от эффекта совета (недобор):
        // общая подпись верна для обоих, «Изменение недобора, %» подписывало прирост выручки.
        'change_percent' => 'Изменение, %',
        'shortfall_at_recommendation' => 'Недобор при совете',

        // --- Анализ состава чека (с чем покупают вместе) --------------------
        // Без подписей эти поля инструмента уходили в легенду графика
        // и заголовки карточек как есть: «baskets_together»,
        // «baskets_with_partner», «support_percent» латиницей.
        'partner' => 'Товар-сосед',
        'item_a' => 'Товар А',
        'item_b' => 'Товар Б',
        'baskets_together' => 'Совместных чеков',
        'baskets_with_partner' => 'Чеков с соседом',
        'baskets_with_a' => 'Чеков с товаром А',
        'baskets_with_b' => 'Чеков с товаром Б',
        'baskets_expected' => 'Ожидалось чеков',
        'support_percent' => 'Поддержка, %',
        'confidence_percent' => 'Достоверность, %',
        'confidence_a_to_b_percent' => 'Достоверность А→Б, %',
        // Lift по-русски — «лифт» (так он значится и в глоссарии агента): подпись в легенде
        // графика не должна быть единственным латинским словом среди русских.
        'lift' => 'Лифт',
        // Разбор изменения: ряды графика «было — стало» и вклад позиции.
        // Прогон 03.10.2026: в легенде стояли «current», «baseline» и «contribution_percent».
        'current' => 'Текущий период',
        'baseline' => 'Предыдущий период',
        'contribution_percent' => 'Вклад в изменение, %',
        // Время обработки заказов: часы между созданием и обновлением.
        'average_hours' => 'Среднее время, ч',
        'median_hours' => 'Медианное время, ч',
        'p90_hours' => 'Время у 90 % заказов, ч',
        // --- Регистры поставок, расчётов, карт и пересчётов (подписи совпадают с метками AnalyticsSchema) ---
        'is_folder' => 'Папка',
        'to_pay' => 'К оплате в движении',
        'to_receive' => 'К поступлению в движении',
        'retail_amount' => 'Розничная сумма',
        'sales_amount' => 'Продажи по картам',
        'returns_amount' => 'Возвраты по картам',
        'records' => 'Записи регистра',
        'incoming_amount' => 'Приход по регистру взаиморасчётов с клиентами',
        'outgoing_amount' => 'Расход по регистру взаиморасчётов с клиентами',
        'source_warehouse' => 'Склад-источник',
        'delivery_amount' => 'Стоимость поставок в магазины',
        'cards' => 'Карт в строке',
        'discount_sales' => 'Продажи по дисконтным картам',
        'to_acts' => 'К оформлению актами',
        'to_orders' => 'К оформлению ордерами',
        'last_receipt_date' => 'Последнее поступление',
        'supplier_article' => 'Артикул поставщика',
        'incoming_quantity' => 'Приход по регистру заказов поставщикам',
        'outgoing_quantity' => 'Расход по регистру заказов поставщикам',

        // --- Колонки витрины движка SQL ---------------------------------------
        // Без подписи имя колонки уходило в заголовок, в «отбор — …» и в прозу ответа латиницей.
        'accrued' => 'Начислено поставщику',
        'as_of' => 'Дата снимка остатков',
        'available_real' => 'Доступно на складе',
        'brand' => 'Бренд',
        'brand_known' => 'Бренд определён',
        'code' => 'Код',
        'contract_name' => 'Название договора',
        'cost_known' => 'Себестоимость известна',
        'daily_sales' => 'Продажи в день',
        'day_complete' => 'День загружен полностью',
        'days_without_sales' => 'Дней без продаж',
        'debt_delta' => 'Изменение долга',
        'distinct_items' => 'Разных товаров',
        'first_sale_date' => 'Первая продажа',
        'flavor' => 'Вкус',
        'from_store' => 'Откуда',
        'from_store_number' => 'Номер магазина-отправителя',
        'has_sales' => 'Есть продажи',
        'is_deleted' => 'Помечен на удаление',
        'is_internal_supplier' => 'Внутренний поставщик',
        'is_negative' => 'Отрицательная строка',
        'is_sale_price_list' => 'Розничная цена',
        'is_shortage' => 'Не хватает',
        'is_virtual_layer' => 'Условный остаток производства',
        'last_sale_date' => 'Последняя продажа',
        'last_sale_price' => 'Последняя цена продажи',
        'list_price' => 'Справочная цена',
        'margin_known' => 'Маржа по известной себестоимости',
        'name_percent' => 'Процент в названии',
        'package' => 'Тара',
        'quantity_kg' => 'Количество, кг',
        'quantity_pcs' => 'Количество, шт',
        'quantity_real' => 'Остаток',
        'quantity_real_kg' => 'Остаток, кг',
        'quantity_real_pcs' => 'Остаток, шт',
        'reason_text' => 'Основание',
        'repaid' => 'Погашено поставщику',
        'revenue_with_cost' => 'Выручка с известной себестоимостью',
        'sales_through' => 'Продажи по дату',
        'store' => 'Магазин',
        'store_kind' => 'Тип точки',
        'store_number' => 'Номер магазина',
        'store_place' => 'Место',
        'supplier_family' => 'Группа поставщика',
        'to_store' => 'Куда',
        'to_store_number' => 'Номер магазина-получателя',
        'unit_price' => 'Цена за единицу',
        'value_at_cost' => 'Стоимость по себестоимости',
        'value_at_price' => 'Стоимость по цене продажи',
        'volume_l' => 'Объём, л',
        'weight_g' => 'Вес, г',

        // Заказы, поступления, пересчёты, смены, движения и проводки, подключённые к чату 24.12.2026.
        'ordered' => 'Заказано',
        'ordered_pcs' => 'Заказано, шт',
        'ordered_kg' => 'Заказано, кг',
        'received_pcs' => 'Поступило, шт',
        'received_kg' => 'Поступило, кг',
        'issued_pcs' => 'Ушло, шт',
        'issued_kg' => 'Ушло, кг',
        'document_kind' => 'Вид документа',
        'is_from_supplier' => 'От поставщика',
        'last_price' => 'Цена последней поставки',
        'diff_pcs' => 'Разница, шт',
        'diff_kg' => 'Разница, кг',
        'amount_diff' => 'Разница в деньгах',
        'shift_hours' => 'Длительность смены, ч',
        'shift_time_status' => 'Проверка времени смены',
        'charged' => 'Начислено покупателям',
        'paid' => 'Оплачено покупателями',
        'debit_name' => 'Название счёта дебета',
        'credit_name' => 'Название счёта кредита',
        'revenue_net' => 'Выручка по бухгалтерии',
        'cost_net' => 'Себестоимость по бухгалтерии',
        'expense_net' => 'Расходы по бухгалтерии',

        // --- Поля расчётов, выходившие в легенду и заголовки как есть --------
        'confidence' => 'Достоверность',
        'sales_rows_in_data' => 'Строк продаж',
        'lines_count' => 'Строк',
        'products_shown' => 'Товаров показано',
        'revenue_per_day' => 'Выручка в день',
        'margin_per_day' => 'Маржа в день',
        'weekday' => 'День недели',
        'total_revenue' => 'Выручка',
        'total_margin' => 'Маржа',
        'total_cost' => 'Себестоимость',
        'item_name' => 'Товар',
        'sale_hour' => 'Час продажи',
        'sale_date' => 'Дата продажи',
        'sold_kg' => 'Продано, кг',
        'sold_pcs' => 'Продано, шт',
        'supplier_name' => 'Поставщик',
        'avg_check' => 'Средний чек',
        'receipt_count' => 'Чеков',
        'zero_cost' => 'Без себестоимости',
        'label' => 'Название',
        'document_number' => 'Номер документа',
        'cash_item' => 'Статья движения денег',
        'accounting_warehouse' => 'Склад по бухгалтерии',
        'cash_amount' => 'Сумма наличными',
        'stock_location' => 'Склад',
        'expected_date' => 'Срок поставки',
        'is_closed' => 'Заказ закрыт',
        'payment_method' => 'Способ оплаты',
        'is_return' => 'Возврат',
        'due_date' => 'Дата платежа',
        'commission_amount' => 'Комиссия',
        'auto_discount' => 'Автоматическая скидка',
        'manual_discount' => 'Ручная скидка',
        'accounting_code' => 'Код в бухгалтерии',
        'acc_product' => 'Товар по бухгалтерии',
        'accounting_quantity' => 'Количество по бухгалтерии',
        'origin_location' => 'Склад-отправитель',
        'destination_location' => 'Склад-получатель',
        'amount_without_vat' => 'Сумма без НДС',
        'before_discounts' => 'Сумма до скидок',
        'cash_desk' => 'Касса',
        'cash_flow_item' => 'Статья движения денег',
        'to_deduct' => 'Баллов к списанию',
        'quota' => 'Квота',
        'segment' => 'Сегмент',
        'barcode' => 'Штрихкод',
        'weight' => 'Вес',
        'coefficient' => 'Единиц в упаковке',
        'volume' => 'Объём',
        'produced_quantity' => 'Собрано наборов',
        'component_sku' => 'Артикул составляющей',
        'component_name' => 'Составляющая',
        'component_quantity' => 'Количество составляющей',
        'working_day' => 'Рабочий день',
        'buyer' => 'Покупатель',
        'operation_code' => 'Код операции',
        'sales_source' => 'Источник: отчёт или чек',
    ];

    /**
     * Подпись поля. Незнакомое имя остаётся как есть.
     *
     * Возврат сырого имени намеренно не заменён заглушкой: «—» вместо
     * названия показателя скрывает и то, что подписи нет, и то, какое
     * поле её недосчиталось.
     */
    public static function title(string $field): string
    {
        return self::$declared[$field] ?? self::TITLES[$field] ?? $field;
    }

    /**
     * Подписи, которые инструмент объявил сам для своих полей.
     *
     * Поля загруженного файла заранее неизвестны: столбец «Розничная цена, руб»
     * превращается в имя `roznichnaya_cena_rub`, а показатель получает имя
     * `avg_roznichnaya_cena_rub_0`. В общем словаре таких имён быть не может,
     * и на панели заголовок выходил латиницей. Подпись знает инструмент —
     * он её и объявляет в поле field_labels результата.
     *
     * @var array<string, string>
     */
    private static array $declared = [];

    /**
     * Выполнить сборку, пока действуют подписи из результатов инструментов.
     *
     * Подписи живут только на время сборки и возвращаются к прежним после неё,
     * в том числе при исключении: подпись одного ответа не должна попасть в
     * другой, где то же имя поля означает что-то иное.
     *
     * @template T
     *
     * @param  array<int, object>  $toolCalls  вызовы с результатом в поле result
     * @param  callable(): T  $build
     * @return T
     */
    public static function withDeclared(array $toolCalls, callable $build): mixed
    {
        $before = self::$declared;
        $moneyBefore = self::$declaredMoney;

        $moneyByUnit = [];
        $notMoneyByUnit = [];

        foreach ($toolCalls as $call) {
            $data = is_array($call->result ?? null) && is_array($call->result['data'] ?? null) ? $call->result['data'] : [];

            $unitSaysMoney = self::unitSaysMoney($data);

            if ($unitSaysMoney !== null) {
                $keys = array_merge(self::GENERIC_VALUE_FIELDS, is_string($data['measure_label'] ?? null) ? [$data['measure_label']] : []);

                foreach ($keys as $key) {
                    if ($unitSaysMoney) {
                        $moneyByUnit[$key] = true;
                    } else {
                        $notMoneyByUnit[$key] = true;
                    }
                }
            }

            foreach (is_array($data['field_labels'] ?? null) ? $data['field_labels'] : [] as $field => $label) {
                if (is_string($field) && is_string($label) && $label !== '') {
                    self::$declared[$field] = $label;
                }
            }

            // Какие поля — деньги, знает инструмент: у файла это столбцы,
            // в шапке которых названа валюта.
            foreach (is_array($data['money_fields'] ?? null) ? $data['money_fields'] : [] as $field) {
                if (is_string($field)) {
                    self::$declaredMoney[$field] = true;
                }
            }
        }

        // Общие имена колонок денежными делает только единица результата, и лишь
        // когда ни один другой результат того же ответа не называет их штуками
        // или процентами: при споре безопаснее показать число без знака валюты.
        foreach (array_keys(array_diff_key($moneyByUnit, $notMoneyByUnit)) as $key) {
            self::$declaredMoney[$key] = true;
        }

        try {
            return $build();
        } finally {
            self::$declared = $before;
            self::$declaredMoney = $moneyBefore;
        }
    }

    /**
     * Колонки с общими именами, в которых динамика, разбор изменения и ABC
     * отдают значение показателя: имя колонки не говорит, деньги это или штуки,
     * это говорит единица всего результата. Без неё выручка по месяцам
     * подписывалась как количество — без знака валюты.
     */
    private const GENERIC_VALUE_FIELDS = ['value', 'change_absolute', 'moving_average', 'current', 'baseline'];

    /**
     * Говорит ли единица результата инструмента, что его показатель — деньги.
     *
     * null — результат единицы не называет (или это не результат показателя):
     * тогда ничего не объявляется. Валюта в описании показателей подменяется
     * подключённой: без выбранной валюты она пуста, а у штук, процентов и дней
     * единица непустая, поэтому пустая тоже означает деньги.
     *
     * @param  array<string, mixed>  $data
     */
    private static function unitSaysMoney(array $data): ?bool
    {
        if (! is_string($data['measure_label'] ?? null) || ! is_string($data['unit'] ?? null)) {
            return null;
        }

        $unit = $data['unit'];

        return $unit === '' || $unit === 'money' || isset(Currency::SYMBOLS[strtoupper($unit)]);
    }

    /**
     * Поля, которые инструмент объявил денежными (на время сборки).
     *
     * @var array<string, true>
     */
    private static array $declaredMoney = [];

    /** Объявил ли подпись поля сам инструмент. */
    public static function isDeclared(string $field): bool
    {
        return isset(self::$declared[$field]);
    }

    /**
     * Похоже ли имя на служебный идентификатор: латиница и подчёркивания.
     *
     * Нужно для сторожа: такое имя на экране означает, что подписи нет.
     */
    public static function looksLikeIdentifier(string $text): bool
    {
        return preg_match('/\b[a-z][a-z0-9]*(?:_[a-z0-9]+)+\b/', $text) === 1;
    }

    /** Измеряется ли поле в деньгах. */
    public static function isMoney(string $field): bool
    {
        return in_array($field, self::MONEY, true) || isset(self::$declaredMoney[$field]);
    }

    /** Является ли поле величиной, которую имеет смысл показывать. */
    public static function isMeasure(string $field, mixed $value): bool
    {
        return ! in_array($field, self::IDENTIFIERS, true) && is_numeric($value);
    }

    /**
     * Можно ли складывать это поле по строкам.
     *
     * Два источника, и оба вправе сказать «нет»: правило по имени поля (границы, средние, доли, отношения) и
     * семантический слой, который знает, как поле получено. Счётчик уникальных (`orders_count`, `sku_count`)
     * по имени «складывается», а по категориям — нет: чек с товарами трёх категорий входит в каждую, и сумма строк
     * в 5 раз больше настоящего числа чеков (DATA-016). Слой отвечает только за поля, которые знает схема витрины;
     * об остальных решает имя.
     *
     * @param  string|null  $dimension  колонка разреза (warehouse, category, date…), по которому складывают;
     *                                  null — разрез неизвестен: поле должно складываться по любому разрезу, кроме времени
     */
    public static function isAdditive(string $field, ?string $dimension = null): bool
    {
        if (in_array($field, self::NOT_ADDITIVE, true)) {
            return false;
        }

        // Границы, средние, медианы, доли и отношения не складываются, как бы они
        // ни назывались. Список выше знал только названные вручную: «Чек от» и
        // «Чек до» оставались «аддитивными», и плитка «Итого за период» показывала
        // сумму нижних границ четырёх групп чеков (9 095,80) — число, которого нет
        // ни в одной строке данных и которое читается как величина.
        if (preg_match(
            '/(?:^|_)(?:from|to|average|avg|median|mean|min|max|ratio|share|percent|rate|growth|delta|deviation|variation|score|index|rank|position|days|price|check)(?:$|_)|_per_|^check_|per_m2/u',
            $field,
        ) === 1) {
            return false;
        }

        return self::semanticLayerVerdict($field, $dimension) ?? true;
    }

    /**
     * Ответ семантического слоя о сложении поля; null — слой поля не знает или недоступен.
     */
    private static function semanticLayerVerdict(string $field, ?string $dimension): ?bool
    {
        try {
            return (new SemanticLayer(new AnalyticsSchema))->isAdditiveByName($field, $dimension === null ? null : [$dimension]);
        } catch (\Throwable) {
            // Без приложения (чистый unit-тест) слоя нет: остаётся правило по имени.
            return null;
        }
    }
}
