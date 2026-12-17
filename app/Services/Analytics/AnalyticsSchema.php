<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Exceptions\InvalidAnalyticsQueryException;
use App\Support\Currency;
use App\Support\ProductPackage;

/**
 * Единственный источник правды о витрине данных.
 *
 * Всё, что агент может запросить — таблицы, колонки, показатели, разрезы —
 * описано здесь. QueryCompiler не умеет обращаться ни к чему, что не
 * перечислено в этом классе, поэтому выдуманная моделью колонка приводит
 * к внятной ошибке, а не к запросу в базу.
 *
 * Этот же список отдаётся инструментом describe_data, чтобы модель видела
 * реальную структуру данных и не угадывала названия полей.
 */
final class AnalyticsSchema
{
    public const TABLE_SALES = 'sales';

    public const TABLE_STOCK = 'stock';

    public const TABLE_NOMENCLATURE = 'nomenclature';

    public const TABLE_ORDERS = 'orders';

    public const TABLE_WRITEOFFS = 'writeoffs';

    public const TABLE_COST_HISTORY = 'cost_history';

    public const TABLE_PRICE_HISTORY = 'price_history';

    public const TABLE_STOCK_MOVEMENTS = 'stock_movements';

    public const TABLE_PURCHASES = 'purchases';

    public const TABLE_SUPPLIER_SETTLEMENTS = 'supplier_settlements';

    public const TABLE_RECEIPTS = 'receipts';

    public const TABLE_SUPPLIER_RETURNS = 'supplier_returns';

    public const TABLE_CUSTOMER_RETURNS = 'customer_returns';

    public const TABLE_TRANSFERS = 'transfers';

    public const TABLE_RECOUNTS = 'recounts';

    public const TABLE_INVENTORY_COUNTS = 'inventory_counts';

    public const TABLE_STOCK_SURPLUSES = 'stock_surpluses';

    public const TABLE_LEDGER = 'ledger';

    public const TABLE_SUPPLIER_PAYMENTS = 'supplier_payments';

    public const TABLE_CONTRACTS = 'contracts';

    public const TABLE_CASH_SHIFTS = 'cash_shifts';

    public const TABLE_CARD_PAYMENTS = 'card_payments';

    public const TABLE_CUSTOMER_SETTLEMENTS = 'customer_settlements';

    public const TABLE_DELIVERY_COST = 'delivery_cost';

    public const TABLE_DISCOUNT_CARD_SALES = 'discount_card_sales';

    public const TABLE_PENDING_SURPLUS_SHORTAGE = 'pending_surplus_shortage';

    public const TABLE_SUPPLIER_ITEMS = 'supplier_items';

    public const TABLE_SUPPLIER_ORDERS = 'supplier_orders';

    public const TABLE_ASSORTMENT = 'assortment';

    public const TABLE_CURRENT_PRICES = 'current_prices';

    /**
     * Разрезы по времени, доступные для таблиц с датой.
     *
     * Ключ — имя разреза для модели, значение — шаблон выражения ClickHouse,
     * где :column подставляется именем колонки с датой из описания таблицы.
     */
    private const TIME_GRAINS = [
        'day' => 'toDate(:column)',
        'week' => 'toMonday(:column)',
        'month' => 'toStartOfMonth(:column)',
        'quarter' => 'toStartOfQuarter(:column)',
        'year' => 'toStartOfYear(:column)',

        // День недели — не отрезок времени, а повторяющийся разрез: он
        // отвечает на «в какой день лучше торгуем», а не «как менялось».
        // Без него вопрос «какая выручка в понедельник» получал итог
        // за тридцать дней — уверенный ответ не о том, о чём спросили.
        //
        // Название разворачивается прямо в запросе: разрез, возвращающий
        // числа от 1 до 7, читателю ничего не говорит, а раскладывать их
        // в дни недели на стороне модели значило бы отдать ей вычисление.
        'weekday' => "arrayElement(['Понедельник', 'Вторник', 'Среда', 'Четверг', 'Пятница', 'Суббота', 'Воскресенье'], toDayOfWeek(:column))",
        'day_type' => "if(toDayOfWeek(:column) IN (6, 7), 'Выходные', 'Будни')",
    ];

    /**
     * @var array<string, array{
     *     label: string,
     *     description: string,
     *     date_column: string|null,
     *     columns: array<string, array{type: string, label: string}>,
     *     measures: array<string, array{expression: string, label: string, unit: string}>,
     *     enumerable: list<string>
     * }>
     */
    private const TABLES = [
        self::TABLE_SALES => [
            'label' => 'Продажи',
            'description' => 'Строки продаж по дням: выручка, себестоимость, маржа, количество. '
                .'Одна строка — позиция в документе продажи.',
            'date_column' => 'date',
            'columns' => [
                'date' => ['type' => 'date', 'label' => 'Дата продажи'],
                'sku' => ['type' => 'string', 'label' => 'Артикул'],
                'product_name' => ['type' => 'string', 'label' => 'Наименование товара'],
                'category' => ['type' => 'string', 'label' => 'Категория'],
                'warehouse' => ['type' => 'string', 'label' => 'Склад'],
                'document_id' => ['type' => 'string', 'label' => 'Документ продажи'],
                'quantity' => ['type' => 'number', 'label' => 'Количество'],
                'revenue' => ['type' => 'number', 'label' => 'Выручка'],
                'cost' => ['type' => 'number', 'label' => 'Себестоимость'],
                'margin' => ['type' => 'number', 'label' => 'Маржа'],
            ],
            'measures' => [
                'revenue' => [
                    'expression' => 'sum(revenue)',
                    'label' => 'Выручка',
                    'unit' => 'RUB',
                ],
                'cost' => [
                    'expression' => 'sum(cost)',
                    'label' => 'Себестоимость',
                    'unit' => 'RUB',
                ],
                'margin' => [
                    'expression' => 'sum(margin)',
                    'label' => 'Маржа',
                    'unit' => 'RUB',
                ],
                'margin_percent' => [
                    'expression' => '100 * sum(margin) / nullIf(sum(revenue), 0)',
                    'label' => 'Рентабельность',
                    'unit' => '%',
                ],                // Наценка и рентабельность — разные величины, и подменять
                // одну другой нельзя: наценка считается от себестоимости,
                // рентабельность — от выручки. Товар с себестоимостью 100
                // и ценой 150 имеет наценку 50 % и рентабельность 33 %.
                //
                // Живой вопрос «какая наценка на молоко» уходил в обзор
                // продаж и получал ответ «наценка от 4 698 до 17 552 руб» —
                // это маржа в рублях, названная наценкой. Число настоящее,
                // величина не та, и проценты с рублями читатель не спутает
                // только потому, что рубли подписаны.
                'markup_percent' => [
                    'expression' => '100 * sum(margin) / nullIf(sum(cost), 0)',
                    'label' => 'Наценка',
                    'unit' => '%',
                ],
                'quantity' => [
                    'expression' => 'sum(quantity)',
                    'label' => 'Количество',
                    // «Ед.», а не «шт», и это не придирка к слову.
                    //
                    // Витрина смешивает единицы измерения: 8 400 позиций
                    // из 10 000 считаются штуками, 1 600 — килограммами.
                    // Сумма по ним — величина без единой единицы измерения,
                    // и подпись «шт» превращала её в ложное утверждение:
                    // на живом вопросе «у каких товаров больше остатков»
                    // агент назвал 1 831,28 кг мяса «1 831,28 шт.» —
                    // отсюда и невозможные дробные штуки.
                    'unit' => 'ед.',
                    'mixed_units' => true,
                ],
                'orders_count' => [
                    'expression' => 'uniqExact(document_id)',
                    'label' => 'Количество чеков',
                    // Здесь «шт» верно: чек — сущность дискретная,
                    // и в килограммах он не измеряется.
                    'unit' => 'шт',
                ],
                'average_check' => [
                    'expression' => 'sum(revenue) / nullIf(uniqExact(document_id), 0)',
                    'label' => 'Средний чек',
                    'unit' => 'RUB',
                ],
                'average_price' => [
                    'expression' => 'sum(revenue) / nullIf(sum(quantity), 0)',
                    'label' => 'Средняя цена продажи',
                    'unit' => 'RUB',
                    // Делится на то же смешанное количество, что и «Количество»,
                    // и потому наследует его беду: за июль 2026 общая цифра —
                    // 495,44 ₽, тогда как штучный товар продавался по 480,41 ₽
                    // за штуку, а весовой по 637,38 ₽ за килограмм. Число
                    // 495,44 не является ценой ни того, ни другого — это рубли
                    // на единицу, которой не существует.
                    'mixed_units' => true,
                ],
                'average_line_price' => [
                    'expression' => 'avg(revenue / nullIf(quantity, 0))',
                    'label' => 'Средняя цена по строкам продажи',
                    'unit' => 'RUB',
                    'mixed_units' => true,
                ],
                'sku_count' => [
                    'expression' => 'uniqExact(sku)',
                    'label' => 'Количество артикулов',
                    'unit' => 'шт',
                ],
                // Сколько РАЗЛИЧНЫХ дней попало в строку.
                //
                // Нужен там, где строки собраны из разного числа дней:
                // в разрезе по дням недели за 1–13 августа суббот две,
                // а пятница одна. Итог по пятнице оказывался наименьшим
                // просто потому, что дней в ней вдвое меньше, и ответ
                // называл её худшим днём недели — вывод, которого в данных
                // нет. Число дней в строке делает сравнение проверяемым.
                'days_count' => [
                    'expression' => 'uniqExact(date)',
                    'label' => 'Дней в периоде',
                    'unit' => 'дн.',
                ],
            ],
            // Производные отборы: условие, которого нет колонкой, но которое можно записать запросом к самой таблице.
            // `:scope_and` в подзапросе — место условия по закреплённым категориям (« AND …» или пусто): без метки области
            // подзапрос к sales отклоняется проверкой CategoryScope, и категорийному менеджеру такой отбор недоступен (DATA-004).
            // Сужение подзапроса до его категорий результат не меняет: у артикула одна категория.
            // Только отбор: разрезом или показателем они не бывают, поэтому и в columns() их нет.
            'derived_filters' => [
                // Штучный товар — тот, у которого в продажах нет дробных количеств. Количество у весовых — килограммы,
                // у штучных — штуки: ранжировать их в одном списке «по штукам» нельзя, наименьшими всегда оказывались бы
                // весовые с 0,32 кг. Определение берётся из самих данных, а не из ярлыков единиц конкретной базы.
                'piece_goods' => [
                    'type' => 'number',
                    'label' => 'Штучные товары (без дробных количеств)',
                    'sql' => 'sku NOT IN (SELECT sku FROM :database.sales WHERE quantity != floor(quantity):scope_and)',
                ],
                // Упаковки колонкой нет: она записана пометкой в названии («с/б», «т/п»).
                'packaging' => [
                    'type' => 'string',
                    'label' => 'Упаковка',
                    'marks' => ProductPackage::MARKS,
                ],
                // Выходные — суббота и воскресенье. Нужны вопросам «сколько чеков в выходные»: разрез по дням недели даёт
                // две строки, а сумму двух строк модель вычислять не должна.
                'is_weekend' => [
                    'type' => 'number',
                    'label' => 'Выходной день (суббота, воскресенье)',
                    'sql' => 'toDayOfWeek(date) IN (6, 7)',
                ],
                // Цена продажи за единицу в строке продажи: выручка строки, делённая на её количество.
                // Нужна вопросам «товары дороже 1000 за единицу»: цены в продажах нет колонкой.
                'unit_price' => [
                    'type' => 'number',
                    'label' => 'Цена продажи за единицу (выручка строки / количество)',
                    'expression' => 'revenue / nullIf(quantity, 0)',
                ],
                // Сумма ЧЕКА целиком: выручка по всем позициям одного документа продажи. «Сколько чеков больше 1000» нельзя
                // посчитать порогом по строке (строка — одна позиция чека) или по показателю в разрезе (чеков миллионы):
                // чек отбирается подзапросом, который складывает его позиции за тот же период и сравнивает сумму с числом.
                'check_total' => [
                    'type' => 'number',
                    'label' => 'Сумма чека (выручка по всем позициям документа продажи)',
                    'document_total_sql' => 'document_id IN (SELECT document_id FROM :database.sales WHERE :scope GROUP BY document_id HAVING round(sum(revenue), 2) :op :value)',
                ],
            ],
            'enumerable' => ['category', 'warehouse'],
        ],

        self::TABLE_STOCK => [
            'label' => 'Остатки',
            'description' => 'Текущие остатки по артикулам и складам: количество, резерв, цена. '
                .'Снимок на дату остатков (колонка period), истории не содержит.',
            'date_column' => null,
            'columns' => [
                'sku' => ['type' => 'string', 'label' => 'Артикул'],
                'product_name' => ['type' => 'string', 'label' => 'Наименование товара'],
                'category' => ['type' => 'string', 'label' => 'Категория'],
                'warehouse' => ['type' => 'string', 'label' => 'Склад'],
                'quantity' => ['type' => 'number', 'label' => 'Остаток'],
                'reserved' => ['type' => 'number', 'label' => 'В резерве'],
                'price' => ['type' => 'number', 'label' => 'Цена'],
                'updated_at' => ['type' => 'datetime', 'label' => 'Загружено в витрину'],
                'period' => ['type' => 'date', 'label' => 'Дата остатков'],
                'unit_cost' => ['type' => 'number', 'label' => 'Себестоимость единицы (из регистра себестоимости; 0 — не известна)'],
            ],
            'measures' => [
                // Остатки смешивают единицы так же, как и продажи: мясо,
                // рыба и овощи лежат в килограммах, всё прочее — в штуках.
                'quantity' => [
                    'expression' => 'sum(quantity)',
                    'label' => 'Остаток',
                    'unit' => 'ед.',
                    'mixed_units' => true,
                ],
                'reserved' => [
                    'expression' => 'sum(reserved)',
                    'label' => 'В резерве',
                    'unit' => 'ед.',
                    'mixed_units' => true,
                ],
                'available' => [
                    'expression' => 'sum(quantity) - sum(reserved)',
                    'label' => 'Доступно',
                    'unit' => 'ед.',
                    'mixed_units' => true,
                ],
                'stock_value' => [
                    'expression' => 'sum(quantity * price)',
                    'label' => 'Стоимость запаса',
                    'unit' => 'RUB',
                ],
                'sku_count' => [
                    'expression' => 'uniqExact(sku)',
                    'label' => 'Количество артикулов',
                    'unit' => 'шт',
                ],
                // «На скольких складах есть товар» — число различных складов, а не число строк перечня:
                // модель считала строки сама и ошибалась.
                'warehouse_count' => [
                    'expression' => 'uniqExact(warehouse)',
                    'label' => 'Складов',
                    'unit' => 'шт',
                ],
                // Цена лежит и в остатках — своя у каждого склада. Показателей
                // по ней тут не было вовсе, и вопрос «какая цена и остаток
                // у сыра» получал ответ «остатки есть, информация о цене
                // отсутствует» — при заполненном столбце цены в той же
                // строке, из которой брался остаток.
                'average_price' => [
                    'expression' => 'avg(price)',
                    'label' => 'Средняя цена',
                    'unit' => 'RUB',
                ],
                'min_price' => [
                    'expression' => 'min(price)',
                    'label' => 'Самая низкая цена',
                    'unit' => 'RUB',
                ],
                'max_price' => [
                    'expression' => 'max(price)',
                    'label' => 'Самая высокая цена',
                    'unit' => 'RUB',
                ],
            ],
            'enumerable' => ['category', 'warehouse'],
            // Условный слой остатка 1С (VirtualStockRule): строка остатка, которая не лежит на полке. Условие собирает компилятор из правила
            // (порог и список настоящих партий — в config/chat.php), а не записывается здесь: eq 0 — настоящие строки, eq 1 — условные.
            'derived_filters' => [
                'virtual_stock_layer' => [
                    'type' => 'number',
                    'label' => 'Условный слой остатка 1С (1 — условный, 0 — настоящий)',
                    'rule' => 'virtual_stock',
                ],
            ],
        ],

        self::TABLE_NOMENCLATURE => [
            'label' => 'Номенклатура',
            'description' => 'Справочник товаров: артикул, наименование, категория, единица, цена.',
            'date_column' => null,
            // Позиции справочника, по которым в названный период не было ни одной продажи: разность двух списков считает запрос,
            // а не модель. Значение — две даты (между), эталон продаж — таблица sales той же базы.
            'derived_filters' => [
                'unsold_in_period' => [
                    'type' => 'date',
                    'label' => 'Не продавался в периоде',
                    'range_sql' => 'sku NOT IN (SELECT sku FROM :database.sales WHERE date >= :from AND date <= :to:scope_and)',
                ],
            ],
            'columns' => [
                'is_folder' => ['type' => 'number', 'label' => 'Папка'],
                'sku' => ['type' => 'string', 'label' => 'Артикул'],
                'name' => ['type' => 'string', 'label' => 'Наименование'],
                'category' => ['type' => 'string', 'label' => 'Категория'],
                'unit' => ['type' => 'string', 'label' => 'Единица измерения'],
                'article' => ['type' => 'string', 'label' => 'Артикул поставщика'],
                'price' => ['type' => 'number', 'label' => 'Цена'],
                'is_active' => ['type' => 'number', 'label' => 'Активен (1/0)'],
                'updated_at' => ['type' => 'datetime', 'label' => 'Обновлено'],
            ],
            'measures' => [
                'sku_count' => [
                    'expression' => 'uniqExact(sku)',
                    'label' => 'Количество артикулов',
                    'unit' => 'шт',
                ],
                'average_price' => [
                    'expression' => 'avg(price)',
                    'label' => 'Средняя цена',
                    'unit' => 'RUB',
                ],
                // Края разброса считаются по ВСЕЙ выборке, а не по показанным
                // строкам, и потому нужны отдельными показателями.
                //
                // Живой вопрос «сколько стоит лимонады»: перечень обрывается
                // на двадцати самых дорогих, и разброс из него получался
                // «от 269 до 689 ₽» при настоящем «от 36,90 до 689» по всем
                // 113 позициям. Край показанного перечня — не край данных.
                'min_price' => [
                    'expression' => 'min(price)',
                    'label' => 'Самая низкая цена',
                    'unit' => 'RUB',
                ],
                'max_price' => [
                    'expression' => 'max(price)',
                    'label' => 'Самая высокая цена',
                    'unit' => 'RUB',
                ],
            ],
            'enumerable' => ['category', 'unit'],
        ],

        self::TABLE_ORDERS => [
            'label' => 'Заказы',
            'description' => 'Заказы клиентов: статус, сумма, количество позиций, склад, даты.',
            'date_column' => 'created_at',
            'columns' => [
                'order_id' => ['type' => 'string', 'label' => 'Номер заказа'],
                'customer_name' => ['type' => 'string', 'label' => 'Клиент'],
                'status' => ['type' => 'string', 'label' => 'Статус'],
                'warehouse' => ['type' => 'string', 'label' => 'Склад'],
                'total_amount' => ['type' => 'number', 'label' => 'Сумма заказа'],
                'items_count' => ['type' => 'number', 'label' => 'Позиций в заказе'],
                'created_at' => ['type' => 'datetime', 'label' => 'Создан'],
                'updated_at' => ['type' => 'datetime', 'label' => 'Обновлён'],
            ],
            'measures' => [
                'orders_count' => [
                    'expression' => 'uniqExact(order_id)',
                    'label' => 'Количество заказов',
                    'unit' => 'шт',
                ],
                'total_amount' => [
                    'expression' => 'sum(total_amount)',
                    'label' => 'Сумма заказов',
                    'unit' => 'RUB',
                ],
                'average_order' => [
                    'expression' => 'sum(total_amount) / nullIf(uniqExact(order_id), 0)',
                    'label' => 'Средний заказ',
                    'unit' => 'RUB',
                ],
                'items_count' => [
                    'expression' => 'sum(items_count)',
                    'label' => 'Позиций всего',
                    'unit' => 'шт',
                ],
                'customers_count' => [
                    'expression' => 'uniqExact(customer_name)',
                    'label' => 'Количество клиентов',
                    'unit' => 'шт',
                ],
                'max_order' => [
                    'expression' => 'max(total_amount)',
                    'label' => 'Самый крупный заказ',
                    'unit' => 'RUB',
                ],
                // Сколько разных календарных месяцев у клиента есть заказы: «заказывали и в июле, и в августе» —
                // это не меньше двух месяцев из названных, и считает это запрос, а не пересечение списков в голове модели.
                'active_months' => [
                    'expression' => 'uniqExact(toStartOfMonth(created_at))',
                    'label' => 'Месяцев с заказами',
                    'unit' => 'шт',
                ],
            ],
            'enumerable' => ['status', 'warehouse'],
        ],

        // Списания. Источник — проведённые документы «Списание товаров» розничной базы (сверено с шапкой документов
        // до копейки). Вопросы про брак, просрочку и порчу прежде получали отказ «таких данных нет».
        self::TABLE_WRITEOFFS => [
            'label' => 'Списания',
            'description' => 'Списания товаров: проведённые документы «Списание товаров» (брак, просрочка, порча, внутренние нужды, '
                .'ингредиенты кофеен и др.). Одна строка — позиция документа. Вид списания — колонка operation; основание — свободный '
                .'текст кассира, в большинстве документов пустой, поэтому по нему причину не определять. Сумма — как записана в документе '
                .'списания (учётная цена документа), к выручке она не относится. Окно — три месяца.',
            'date_column' => 'date',
            'columns' => [
                'date' => ['type' => 'date', 'label' => 'Дата списания'],
                'document_id' => ['type' => 'string', 'label' => 'Документ списания'],
                'warehouse' => ['type' => 'string', 'label' => 'Склад'],
                'sku' => ['type' => 'string', 'label' => 'Артикул'],
                'product_name' => ['type' => 'string', 'label' => 'Наименование товара'],
                'category' => ['type' => 'string', 'label' => 'Категория'],
                'operation' => ['type' => 'string', 'label' => 'Вид списания'],
                'reason' => ['type' => 'string', 'label' => 'Основание списания (текст из документа, чаще пустое)'],
                'quantity' => ['type' => 'number', 'label' => 'Количество'],
                'amount' => ['type' => 'number', 'label' => 'Сумма списания'],
            ],
            'measures' => [
                'writeoff_amount' => [
                    'expression' => 'sum(amount)',
                    'label' => 'Сумма списаний',
                    'unit' => 'RUB',
                ],
                'quantity' => [
                    'expression' => 'sum(quantity)',
                    'label' => 'Списано, количество',
                    'unit' => 'ед.',
                    'mixed_units' => true,
                ],
                'documents_count' => [
                    'expression' => 'uniqExact(document_id)',
                    'label' => 'Количество документов списания',
                    'unit' => 'шт',
                ],
                'sku_count' => [
                    'expression' => 'uniqExact(sku)',
                    'label' => 'Количество артикулов',
                    'unit' => 'шт',
                ],
                'days_count' => [
                    'expression' => 'uniqExact(date)',
                    'label' => 'Дней в периоде',
                    'unit' => 'дн.',
                ],
            ],
            'enumerable' => ['category', 'warehouse', 'operation'],
        ],

        // История себестоимости: запись регистра на начало месяца по магазину и товару.
        self::TABLE_COST_HISTORY => [
            'label' => 'История себестоимости',
            'description' => 'Себестоимость единицы товара по магазинам: записи регистра себестоимости на начало каждого месяца '
                .'(1С меняет её раз в месяц). Дата записи — первое число месяца, действует до следующей записи. Только записи с '
                .'положительной себестоимостью: товар без записи себестоимости здесь отсутствует.',
            'date_column' => 'date',
            'columns' => [
                'date' => ['type' => 'date', 'label' => 'Дата записи (начало месяца)'],
                'warehouse' => ['type' => 'string', 'label' => 'Склад'],
                'sku' => ['type' => 'string', 'label' => 'Артикул'],
                'product_name' => ['type' => 'string', 'label' => 'Наименование товара'],
                'category' => ['type' => 'string', 'label' => 'Категория'],
                'unit_cost' => ['type' => 'number', 'label' => 'Себестоимость единицы'],
            ],
            'measures' => [
                'average_unit_cost' => [
                    'expression' => 'avg(unit_cost)',
                    'label' => 'Средняя себестоимость единицы',
                    'unit' => 'RUB',
                    'mixed_units' => true,
                ],
                'min_unit_cost' => [
                    'expression' => 'min(unit_cost)',
                    'label' => 'Наименьшая себестоимость единицы',
                    'unit' => 'RUB',
                    'mixed_units' => true,
                ],
                'max_unit_cost' => [
                    'expression' => 'max(unit_cost)',
                    'label' => 'Наибольшая себестоимость единицы',
                    'unit' => 'RUB',
                    'mixed_units' => true,
                ],
                'sku_count' => [
                    'expression' => 'uniqExact(sku)',
                    'label' => 'Количество артикулов',
                    'unit' => 'шт',
                ],
            ],
            'enumerable' => ['category', 'warehouse'],
        ],

        // Записи регистра цен. Видов цен в базе около тридцати, названий у них в выгрузке нет.
        self::TABLE_PRICE_HISTORY => [
            'label' => 'История цен (записи регистра)',
            'description' => 'Записи регистра цен номенклатуры: цена товара определённого вида цены с момента записи. Вид цены '
                .'(price_type) — служебный код без названия, их около тридцати (по магазинам и условиям), поэтому цены разных видов '
                .'нельзя складывать и сравнивать, а какой из них розничный — в данных не сказано: не называй вид «розничной ценой». '
                .'Фактическая цена продажи по дням — это выручка, делённая на количество в таблице продаж (показатель «Средняя цена продажи»).',
            'date_column' => 'date',
            'columns' => [
                'date' => ['type' => 'date', 'label' => 'Дата записи цены'],
                'changed_at' => ['type' => 'datetime', 'label' => 'Момент записи цены'],
                'price_type' => ['type' => 'string', 'label' => 'Вид цены (код, без названия)'],
                'sku' => ['type' => 'string', 'label' => 'Артикул'],
                'product_name' => ['type' => 'string', 'label' => 'Наименование товара'],
                'category' => ['type' => 'string', 'label' => 'Категория'],
                'price' => ['type' => 'number', 'label' => 'Цена'],
            ],
            'measures' => [
                'average_price' => [
                    'expression' => 'avg(price)',
                    'label' => 'Средняя цена в записях',
                    'unit' => 'RUB',
                    'mixed_units' => true,
                ],
                'min_price' => [
                    'expression' => 'min(price)',
                    'label' => 'Наименьшая цена в записях',
                    'unit' => 'RUB',
                    'mixed_units' => true,
                ],
                'max_price' => [
                    'expression' => 'max(price)',
                    'label' => 'Наибольшая цена в записях',
                    'unit' => 'RUB',
                    'mixed_units' => true,
                ],
                'price_records' => [
                    'expression' => 'count()',
                    'label' => 'Записей цены',
                    'unit' => 'шт',
                ],
                'sku_count' => [
                    'expression' => 'uniqExact(sku)',
                    'label' => 'Количество артикулов',
                    'unit' => 'шт',
                ],
            ],
            'enumerable' => ['category', 'price_type'],
        ],

        // Движения товара по складам: приход и расход по дням.
        self::TABLE_STOCK_MOVEMENTS => [
            'label' => 'Движения товара по складам',
            'description' => 'Приход и расход товара по дням, магазинам и видам документов (регистр «Товары на складах»): received — '
                .'пришло на склад, issued — ушло со склада (продажи, списания, перемещения — различаются видом документа). Это движения, '
                .'а не остаток: остатка на прошлые даты в базе нет, его можно восстановить только по текущему остатку и движениям. '
                .'Виды документов, кроме «Списание товаров», в базе названий не имеют и подписаны «Документ вида …» — не называй их '
                .'поступлением, возвратом или перемещением. Условные движения товаров собственного производства (от 90 000 за раз) не загружены.',
            'date_column' => 'date',
            'columns' => [
                'date' => ['type' => 'date', 'label' => 'Дата движения'],
                'warehouse' => ['type' => 'string', 'label' => 'Склад'],
                'sku' => ['type' => 'string', 'label' => 'Артикул'],
                'product_name' => ['type' => 'string', 'label' => 'Наименование товара'],
                'category' => ['type' => 'string', 'label' => 'Категория'],
                'document_type' => ['type' => 'string', 'label' => 'Вид документа движения'],
                'received' => ['type' => 'number', 'label' => 'Пришло'],
                'issued' => ['type' => 'number', 'label' => 'Ушло'],
                'lines' => ['type' => 'number', 'label' => 'Строк движений в регистре'],
            ],
            'measures' => [
                'received' => [
                    'expression' => 'sum(received)',
                    'label' => 'Пришло на склад',
                    'unit' => 'ед.',
                    'mixed_units' => true,
                ],
                'issued' => [
                    'expression' => 'sum(issued)',
                    'label' => 'Ушло со склада',
                    'unit' => 'ед.',
                    'mixed_units' => true,
                ],
                'net_movement' => [
                    'expression' => 'sum(received) - sum(issued)',
                    'label' => 'Чистое движение (пришло минус ушло)',
                    'unit' => 'ед.',
                    'mixed_units' => true,
                ],
                'sku_count' => [
                    'expression' => 'uniqExact(sku)',
                    'label' => 'Количество артикулов',
                    'unit' => 'шт',
                ],
                'days_count' => [
                    'expression' => 'uniqExact(date)',
                    'label' => 'Дней в периоде',
                    'unit' => 'дн.',
                ],
            ],
            'enumerable' => ['category', 'warehouse', 'document_type'],
        ],

        // Закупки, поставщики и складские документы из баз 1С (etl:sqlserver-supply). Сверены с источником до копейки;
        // смысл полей проверен по данным, а не предположен. Расчёты с поставщиками: «Расход» совпадает по сумме с закупками
        // за день (12 223 совпадения против 13 у «Прихода»), поэтому расход — начислено за товар, приход — погашение.
        self::TABLE_PURCHASES => [
            'label' => 'Закупки у поставщиков',
            'description' => 'Закупки товара у поставщиков по дням и магазинам (регистр «Закупки» розничной базы 1С): одна строка — товар одного '
                .'поставщика, пришедший в магазин за день. Поставщик — колонка supplier, это имя контрагента. Сумма — как записана в регистре '
                .'закупок. Среди «поставщиков» есть «Амид РЦ» — внутренний распределительный центр, а не внешний поставщик: если он в '
                .'результате, скажи об этом. Второй источник — поступления по накладным (таблица receipts) — даёт суммы на 20–25 % '
                .'ниже: так записано в самой базе 1С, это не ошибка выгрузки. Закупки и поступления не складывай и не смешивай, называй, из какой таблицы число. '
                .'Окно — три месяца.',
            'date_column' => 'date',
            'columns' => [
                'date' => ['type' => 'date', 'label' => 'Дата закупки'],
                'warehouse' => ['type' => 'string', 'label' => 'Склад (магазин)'],
                'supplier' => ['type' => 'string', 'label' => 'Поставщик'],
                'sku' => ['type' => 'string', 'label' => 'Артикул'],
                'product_name' => ['type' => 'string', 'label' => 'Наименование товара'],
                'category' => ['type' => 'string', 'label' => 'Категория'],
                'quantity' => ['type' => 'number', 'label' => 'Количество'],
                'amount' => ['type' => 'number', 'label' => 'Сумма закупки'],
            ],
            'measures' => [
                'purchase_amount' => [
                    'expression' => 'sum(amount)',
                    'label' => 'Сумма закупок',
                    'unit' => 'RUB',
                ],
                'quantity' => [
                    'expression' => 'sum(quantity)',
                    'label' => 'Закуплено, количество',
                    'unit' => 'ед.',
                    'mixed_units' => true,
                ],
                'suppliers_count' => [
                    'expression' => 'uniqExact(supplier)',
                    'label' => 'Количество поставщиков',
                    'unit' => 'шт',
                ],
                'sku_count' => [
                    'expression' => 'uniqExact(sku)',
                    'label' => 'Количество артикулов',
                    'unit' => 'шт',
                ],
                'days_count' => [
                    'expression' => 'uniqExact(date)',
                    'label' => 'Дней в периоде',
                    'unit' => 'дн.',
                ],
            ],
            'enumerable' => ['category', 'warehouse', 'supplier'],
        ],

        self::TABLE_SUPPLIER_SETTLEMENTS => [
            'label' => 'Расчёты с поставщиками',
            'description' => 'Движения по взаиморасчётам с поставщиками по дням и магазинам (регистр розничной базы). Вид движения (movement): '
                .'«Расход» — начислено поставщику за поставленный товар (сумма совпадает с закупками), «Приход» — погашение долга (оплата или зачёт; '
                .'оплата и зачёт в данных не различаются). Остатка долга на дату в данных НЕТ — только движения за три месяца, поэтому '
                .'называй «начислено», «погашено» и «изменение долга за период» (начислено минус погашено), но не «долг на сегодня» и не «просрочку».',
            'date_column' => 'date',
            'columns' => [
                'to_pay' => ['type' => 'number', 'label' => 'К оплате в движении'],
                'to_receive' => ['type' => 'number', 'label' => 'К поступлению в движении'],
                'date' => ['type' => 'date', 'label' => 'Дата движения'],
                'warehouse' => ['type' => 'string', 'label' => 'Склад (магазин)'],
                'supplier' => ['type' => 'string', 'label' => 'Поставщик'],
                'movement' => ['type' => 'string', 'label' => 'Вид движения (Расход — начислено, Приход — погашено)'],
                'amount' => ['type' => 'number', 'label' => 'Сумма движения'],
            ],
            'measures' => [
                'to_pay' => [
                    'expression' => 'sum(to_pay)',
                    'label' => 'К оплате в движении',
                    'unit' => 'RUB',
                ],
                'to_receive' => [
                    'expression' => 'sum(to_receive)',
                    'label' => 'К поступлению в движении',
                    'unit' => 'RUB',
                ],
                'accrued_amount' => [
                    'expression' => "sumIf(amount, movement = 'Расход')",
                    'label' => 'Начислено поставщикам',
                    'unit' => 'RUB',
                ],
                'repaid_amount' => [
                    'expression' => "sumIf(amount, movement = 'Приход')",
                    'label' => 'Погашено поставщикам',
                    'unit' => 'RUB',
                ],
                'debt_change' => [
                    'expression' => "sumIf(amount, movement = 'Расход') - sumIf(amount, movement = 'Приход')",
                    'label' => 'Изменение долга за период (начислено минус погашено)',
                    'unit' => 'RUB',
                ],
                'suppliers_count' => [
                    'expression' => 'uniqExact(supplier)',
                    'label' => 'Количество поставщиков',
                    'unit' => 'шт',
                ],
            ],
            'enumerable' => ['warehouse', 'supplier', 'movement'],
        ],

        self::TABLE_RECEIPTS => [
            'label' => 'Поступления от поставщиков (накладные)',
            'description' => 'Поступления товара от поставщиков: проведённые документы поступления бухгалтерской базы, одна строка — позиция накладной. '
                .'Сумма — по строкам товаров (НДС шапки в неё не входит). Закупки из регистра розничной базы — таблица purchases, суммы там '
                .'выше на 20–25 % (так записано в самой базе 1С): источники не смешивай и называй, откуда число. Склады здесь названы как в бухгалтерской базе; '
                .'«Центральный склад» и «РЦС1» — не магазины. Окно — три месяца.',
            'date_column' => 'date',
            'columns' => [
                'retail_amount' => ['type' => 'number', 'label' => 'Розничная сумма'],
                'date' => ['type' => 'date', 'label' => 'Дата поступления'],
                'document_id' => ['type' => 'string', 'label' => 'Документ поступления'],
                'warehouse' => ['type' => 'string', 'label' => 'Склад получателя'],
                'supplier' => ['type' => 'string', 'label' => 'Поставщик'],
                'sku' => ['type' => 'string', 'label' => 'Артикул'],
                'product_name' => ['type' => 'string', 'label' => 'Наименование товара'],
                'category' => ['type' => 'string', 'label' => 'Категория'],
                'quantity' => ['type' => 'number', 'label' => 'Количество'],
                'price' => ['type' => 'number', 'label' => 'Цена'],
                'amount' => ['type' => 'number', 'label' => 'Сумма по строке'],
            ],
            'measures' => [
                'retail_amount' => [
                    'expression' => 'sum(retail_amount)',
                    'label' => 'Розничная сумма',
                    'unit' => 'RUB',
                ],
                'receipt_amount' => [
                    'expression' => 'sum(amount)',
                    'label' => 'Сумма поступлений',
                    'price_basis' => 'Сумма строк документа поступления в закупочной оценке (amount). Розничная оценка хранится отдельно в retail_amount.',
                    'unit' => 'RUB',
                ],
                'quantity' => [
                    'expression' => 'sum(quantity)',
                    'label' => 'Поступило, количество',
                    'unit' => 'ед.',
                    'mixed_units' => true,
                ],
                'documents_count' => [
                    'expression' => 'uniqExact(document_id)',
                    'label' => 'Количество накладных',
                    'unit' => 'шт',
                ],
                'suppliers_count' => [
                    'expression' => 'uniqExact(supplier)',
                    'label' => 'Количество поставщиков',
                    'unit' => 'шт',
                ],
                'sku_count' => [
                    'expression' => 'uniqExact(sku)',
                    'label' => 'Количество артикулов',
                    'unit' => 'шт',
                ],
                'average_price' => [
                    'expression' => 'avg(price)',
                    'label' => 'Средняя цена в накладных',
                    'unit' => 'RUB',
                    'mixed_units' => true,
                ],
            ],
            'enumerable' => ['category', 'warehouse', 'supplier'],
        ],

        self::TABLE_SUPPLIER_RETURNS => [
            'label' => 'Возвраты поставщикам',
            'description' => 'Возвраты товара поставщикам: проведённые документы «Возврат поставщику» бухгалтерской базы, одна строка — позиция '
                .'документа. Это возврат ОТ нас поставщику; возврат от покупателей — таблица customer_returns. Окно — три месяца.',
            'date_column' => 'date',
            'columns' => [
                'price' => ['type' => 'number', 'label' => 'Цена строки'],
                'retail_amount' => ['type' => 'number', 'label' => 'Розничная сумма'],
                'date' => ['type' => 'date', 'label' => 'Дата возврата'],
                'document_id' => ['type' => 'string', 'label' => 'Документ возврата'],
                'warehouse' => ['type' => 'string', 'label' => 'Склад'],
                'supplier' => ['type' => 'string', 'label' => 'Поставщик'],
                'sku' => ['type' => 'string', 'label' => 'Артикул'],
                'product_name' => ['type' => 'string', 'label' => 'Наименование товара'],
                'category' => ['type' => 'string', 'label' => 'Категория'],
                'quantity' => ['type' => 'number', 'label' => 'Количество'],
                'amount' => ['type' => 'number', 'label' => 'Сумма по строке'],
            ],
            'measures' => [
                'retail_amount' => [
                    'expression' => 'sum(retail_amount)',
                    'label' => 'Розничная сумма',
                    'unit' => 'RUB',
                ],
                'supplier_return_amount' => [
                    'expression' => 'sum(amount)',
                    'label' => 'Сумма возвратов поставщикам',
                    'price_basis' => 'Сумма строк документа возврата поставщику в закупочной оценке (amount). Розничная оценка хранится отдельно в retail_amount.',
                    'unit' => 'RUB',
                ],
                'quantity' => [
                    'expression' => 'sum(quantity)',
                    'label' => 'Возвращено, количество',
                    'unit' => 'ед.',
                    'mixed_units' => true,
                ],
                'documents_count' => [
                    'expression' => 'uniqExact(document_id)',
                    'label' => 'Количество документов возврата',
                    'unit' => 'шт',
                ],
                'suppliers_count' => [
                    'expression' => 'uniqExact(supplier)',
                    'label' => 'Количество поставщиков',
                    'unit' => 'шт',
                ],
                'sku_count' => [
                    'expression' => 'uniqExact(sku)',
                    'label' => 'Количество артикулов',
                    'unit' => 'шт',
                ],
            ],
            'enumerable' => ['category', 'warehouse', 'supplier'],
        ],

        self::TABLE_CUSTOMER_RETURNS => [
            'label' => 'Возвраты от покупателей',
            'description' => 'Возвраты товара от покупателей: проведённые документы «Возврат товаров от покупателя» розничной базы, одна строка — '
                .'позиция документа. В таблице продаж возвратов нет (там только состоявшиеся продажи), возврат — только здесь. Причины возврата '
                .'в данных нет. Окно — три месяца.',
            'date_column' => 'date',
            'columns' => [
                'price' => ['type' => 'number', 'label' => 'Цена строки'],
                'date' => ['type' => 'date', 'label' => 'Дата возврата'],
                'document_id' => ['type' => 'string', 'label' => 'Документ возврата'],
                'warehouse' => ['type' => 'string', 'label' => 'Склад (магазин)'],
                'sku' => ['type' => 'string', 'label' => 'Артикул'],
                'product_name' => ['type' => 'string', 'label' => 'Наименование товара'],
                'category' => ['type' => 'string', 'label' => 'Категория'],
                'quantity' => ['type' => 'number', 'label' => 'Количество'],
                'amount' => ['type' => 'number', 'label' => 'Сумма по строке'],
            ],
            'measures' => [
                'customer_return_amount' => [
                    'expression' => 'sum(amount)',
                    'label' => 'Сумма возвратов от покупателей',
                    'unit' => 'RUB',
                ],
                'quantity' => [
                    'expression' => 'sum(quantity)',
                    'label' => 'Возвращено, количество',
                    'unit' => 'ед.',
                    'mixed_units' => true,
                ],
                'documents_count' => [
                    'expression' => 'uniqExact(document_id)',
                    'label' => 'Количество документов возврата',
                    'unit' => 'шт',
                ],
                'sku_count' => [
                    'expression' => 'uniqExact(sku)',
                    'label' => 'Количество артикулов',
                    'unit' => 'шт',
                ],
            ],
            'enumerable' => ['category', 'warehouse'],
        ],

        self::TABLE_TRANSFERS => [
            'label' => 'Перемещения между складами',
            'description' => 'Перемещения товара между складами: проведённые документы «Перемещение товаров», одна строка — позиция документа; '
                .'откуда — from_warehouse, куда — to_warehouse. Центральный склад и распределительные центры тоже называются складами, магазинами '
                .'они не являются. Сумма — по цене документа. Окно — три месяца.',
            'date_column' => 'date',
            'columns' => [
                'price' => ['type' => 'number', 'label' => 'Цена строки'],
                'date' => ['type' => 'date', 'label' => 'Дата перемещения'],
                'document_id' => ['type' => 'string', 'label' => 'Документ перемещения'],
                'from_warehouse' => ['type' => 'string', 'label' => 'Склад-отправитель'],
                'to_warehouse' => ['type' => 'string', 'label' => 'Склад-получатель'],
                'sku' => ['type' => 'string', 'label' => 'Артикул'],
                'product_name' => ['type' => 'string', 'label' => 'Наименование товара'],
                'category' => ['type' => 'string', 'label' => 'Категория'],
                'quantity' => ['type' => 'number', 'label' => 'Количество'],
                'amount' => ['type' => 'number', 'label' => 'Сумма по строке'],
            ],
            'measures' => [
                'transfer_amount' => [
                    'expression' => 'sum(amount)',
                    'label' => 'Сумма перемещений',
                    'unit' => 'RUB',
                ],
                'quantity' => [
                    'expression' => 'sum(quantity)',
                    'label' => 'Перемещено, количество',
                    'unit' => 'ед.',
                    'mixed_units' => true,
                ],
                'documents_count' => [
                    'expression' => 'uniqExact(document_id)',
                    'label' => 'Количество документов перемещения',
                    'unit' => 'шт',
                ],
                'sku_count' => [
                    'expression' => 'uniqExact(sku)',
                    'label' => 'Количество артикулов',
                    'unit' => 'шт',
                ],
            ],
            'enumerable' => ['category', 'from_warehouse', 'to_warehouse'],
        ],

        self::TABLE_RECOUNTS => [
            'label' => 'Пересчёты товаров',
            'description' => 'Пересчёт товаров в магазинах: проведённые документы «Пересчёт товаров», одна строка — позиция. Учёт (book) — сколько '
                .'числилось, факт (fact) — сколько насчитали. Разница «факт минус учёт»: плюс — излишек, минус — недостача. Условные остатки '
                .'товаров собственного производства (9 999 и 10 000 с хвостом, от 90 000, цена 999 999) не загружены. Окно — три месяца.',
            'date_column' => 'date',
            'columns' => [
                'date' => ['type' => 'date', 'label' => 'Дата пересчёта'],
                'document_id' => ['type' => 'string', 'label' => 'Документ пересчёта'],
                'warehouse' => ['type' => 'string', 'label' => 'Склад (магазин)'],
                'sku' => ['type' => 'string', 'label' => 'Артикул'],
                'product_name' => ['type' => 'string', 'label' => 'Наименование товара'],
                'category' => ['type' => 'string', 'label' => 'Категория'],
                'quantity_book' => ['type' => 'number', 'label' => 'Количество по учёту'],
                'quantity_fact' => ['type' => 'number', 'label' => 'Количество по факту'],
                'amount_book' => ['type' => 'number', 'label' => 'Сумма по учёту'],
                'amount_fact' => ['type' => 'number', 'label' => 'Сумма по факту'],
            ],
            'measures' => [
                'amount_difference' => [
                    'expression' => 'sum(amount_fact) - sum(amount_book)',
                    'label' => 'Разница факт минус учёт, сумма (минус — недостача)',
                    'unit' => 'RUB',
                ],
                'shortage_amount' => [
                    'expression' => 'sumIf(amount_book - amount_fact, amount_fact < amount_book)',
                    'label' => 'Недостача по строкам, где факт ниже учёта (сумма)',
                    'unit' => 'RUB',
                ],
                'surplus_amount' => [
                    'expression' => 'sumIf(amount_fact - amount_book, amount_fact > amount_book)',
                    'label' => 'Излишек по строкам, где факт выше учёта (сумма)',
                    'unit' => 'RUB',
                ],
                'quantity_difference' => [
                    'expression' => 'sum(quantity_fact) - sum(quantity_book)',
                    'label' => 'Разница факт минус учёт, количество',
                    'unit' => 'ед.',
                    'mixed_units' => true,
                ],
                'documents_count' => [
                    'expression' => 'uniqExact(document_id)',
                    'label' => 'Количество документов пересчёта',
                    'unit' => 'шт',
                ],
                'sku_count' => [
                    'expression' => 'uniqExact(sku)',
                    'label' => 'Количество артикулов',
                    'unit' => 'шт',
                ],
            ],
            'enumerable' => ['category', 'warehouse'],
        ],

        self::TABLE_INVENTORY_COUNTS => [
            'label' => 'Инвентаризации',
            'description' => 'Инвентаризация товаров: проведённые документы бухгалтерской базы, одна строка — позиция. Учёт (book) — сколько '
                .'числилось, факт (fact) — сколько насчитали. Разница «факт минус учёт»: плюс — излишек, минус — недостача. Склады названы '
                .'как в бухгалтерской базе. Условные остатки собственного производства не загружены. Окно — три месяца.',
            'date_column' => 'date',
            'columns' => [
                'price' => ['type' => 'number', 'label' => 'Цена строки'],
                'date' => ['type' => 'date', 'label' => 'Дата инвентаризации'],
                'document_id' => ['type' => 'string', 'label' => 'Документ инвентаризации'],
                'warehouse' => ['type' => 'string', 'label' => 'Склад'],
                'sku' => ['type' => 'string', 'label' => 'Артикул'],
                'product_name' => ['type' => 'string', 'label' => 'Наименование товара'],
                'category' => ['type' => 'string', 'label' => 'Категория'],
                'quantity_book' => ['type' => 'number', 'label' => 'Количество по учёту'],
                'quantity_fact' => ['type' => 'number', 'label' => 'Количество по факту'],
                'amount_book' => ['type' => 'number', 'label' => 'Сумма по учёту'],
                'amount_fact' => ['type' => 'number', 'label' => 'Сумма по факту'],
            ],
            'measures' => [
                'amount_difference' => [
                    'expression' => 'sum(amount_fact) - sum(amount_book)',
                    'label' => 'Разница факт минус учёт, сумма (минус — недостача)',
                    'unit' => 'RUB',
                ],
                'shortage_amount' => [
                    'expression' => 'sumIf(amount_book - amount_fact, amount_fact < amount_book)',
                    'label' => 'Недостача по строкам, где факт ниже учёта (сумма)',
                    'unit' => 'RUB',
                ],
                'surplus_amount' => [
                    'expression' => 'sumIf(amount_fact - amount_book, amount_fact > amount_book)',
                    'label' => 'Излишек по строкам, где факт выше учёта (сумма)',
                    'unit' => 'RUB',
                ],
                'documents_count' => [
                    'expression' => 'uniqExact(document_id)',
                    'label' => 'Количество документов инвентаризации',
                    'unit' => 'шт',
                ],
                'sku_count' => [
                    'expression' => 'uniqExact(sku)',
                    'label' => 'Количество артикулов',
                    'unit' => 'шт',
                ],
            ],
            'enumerable' => ['category', 'warehouse'],
        ],

        self::TABLE_STOCK_SURPLUSES => [
            'label' => 'Оприходования (излишки)',
            'description' => 'Оприходование товаров: проведённые документы бухгалтерской базы — излишки и ввод товара без поставщика, одна строка — '
                .'позиция. Сумма — по цене документа. Условные остатки собственного производства не загружены. Окно — три месяца.',
            'date_column' => 'date',
            'columns' => [
                'price' => ['type' => 'number', 'label' => 'Цена строки'],
                'retail_amount' => ['type' => 'number', 'label' => 'Розничная сумма'],
                'date' => ['type' => 'date', 'label' => 'Дата оприходования'],
                'document_id' => ['type' => 'string', 'label' => 'Документ оприходования'],
                'warehouse' => ['type' => 'string', 'label' => 'Склад'],
                'sku' => ['type' => 'string', 'label' => 'Артикул'],
                'product_name' => ['type' => 'string', 'label' => 'Наименование товара'],
                'category' => ['type' => 'string', 'label' => 'Категория'],
                'quantity' => ['type' => 'number', 'label' => 'Количество'],
                'amount' => ['type' => 'number', 'label' => 'Сумма по строке'],
            ],
            'measures' => [
                'retail_amount' => [
                    'expression' => 'sum(retail_amount)',
                    'label' => 'Розничная сумма',
                    'unit' => 'RUB',
                ],
                'surplus_amount' => [
                    'expression' => 'sum(amount)',
                    'label' => 'Сумма оприходований',
                    'unit' => 'RUB',
                ],
                'quantity' => [
                    'expression' => 'sum(quantity)',
                    'label' => 'Оприходовано, количество',
                    'unit' => 'ед.',
                    'mixed_units' => true,
                ],
                'documents_count' => [
                    'expression' => 'uniqExact(document_id)',
                    'label' => 'Количество документов оприходования',
                    'unit' => 'шт',
                ],
                'sku_count' => [
                    'expression' => 'uniqExact(sku)',
                    'label' => 'Количество артикулов',
                    'unit' => 'шт',
                ],
            ],
            'enumerable' => ['category', 'warehouse'],
        ],

        self::TABLE_LEDGER => [
            'label' => 'Главная книга (бухгалтерские обороты)',
            'description' => 'Проводки главной книги бухгалтерской базы 1С, сложенные по дню, паре счетов, организации и подразделению: одна строка — '
                .'оборот за день между счётом дебета и счётом кредита. Счета — колонки debit_account / credit_account (код плана счетов) и '
                .'debit_account_name / credit_account_name (код и название счёта, например «62.Р Расчеты с розничными покупателями»): смысл счёта бери из названия в данных, а не из памяти. Сумма — в валюте учёта. '
                .'Расходы, доходы, налоги, расчёты и деньги ищи отбором по счетам; «оборот по дебету счёта X» — отбор debit_account, «по кредиту» — credit_account. '
                .'Содержание проводок и субконто (контрагенты, документы, люди) не загружены — на вопросы «кому» и «по какому документу» отвечай, что в данных этого нет. '
                .'Главная книга — это учёт бухгалтера, а не чеки: суммы с выручкой из таблицы sales не смешивай и называй источник. Окно — три месяца.',
            'date_column' => 'date',
            'columns' => [
                'quantity_debit' => ['type' => 'number', 'label' => 'Количество по дебету'],
                'quantity_credit' => ['type' => 'number', 'label' => 'Количество по кредиту'],
                'date' => ['type' => 'date', 'label' => 'Дата оборота'],
                'debit_account' => ['type' => 'string', 'label' => 'Счёт дебета (код)'],
                'debit_account_name' => ['type' => 'string', 'label' => 'Счёт дебета (код и название)'],
                'credit_account' => ['type' => 'string', 'label' => 'Счёт кредита (код)'],
                'credit_account_name' => ['type' => 'string', 'label' => 'Счёт кредита (код и название)'],
                'organization' => ['type' => 'string', 'label' => 'Организация'],
                'department' => ['type' => 'string', 'label' => 'Подразделение'],
                'amount' => ['type' => 'number', 'label' => 'Сумма оборота'],
                'entries' => ['type' => 'number', 'label' => 'Проводок в обороте'],
            ],
            'measures' => [
                'quantity_debit' => [
                    'expression' => 'sum(quantity_debit)',
                    'label' => 'Количество по дебету',
                    'unit' => 'ед.',
                ],
                'quantity_credit' => [
                    'expression' => 'sum(quantity_credit)',
                    'label' => 'Количество по кредиту',
                    'unit' => 'ед.',
                ],
                'ledger_amount' => [
                    'expression' => 'sum(amount)',
                    'label' => 'Сумма проводок',
                    'unit' => 'RUB',
                ],
                'ledger_entries' => [
                    'expression' => 'sum(entries)',
                    'label' => 'Количество проводок',
                    'unit' => 'шт',
                ],
                'ledger_revenue' => [
                    'expression' => "sumIf(amount, startsWith(credit_account, '90.01')) - sumIf(amount, startsWith(debit_account, '90.01'))",
                    'label' => 'Выручка по проводкам (кредит счёта 90.01 за вычетом сторно)',
                    'unit' => 'RUB',
                ],
                'ledger_cost_of_sales' => [
                    'expression' => "sumIf(amount, startsWith(debit_account, '90.02')) - sumIf(amount, startsWith(credit_account, '90.02'))",
                    'label' => 'Себестоимость продаж по проводкам (дебет счёта 90.02 за вычетом сторно)',
                    'unit' => 'RUB',
                ],
                'ledger_gross_profit' => [
                    'expression' => "(sumIf(amount, startsWith(credit_account, '90.01')) - sumIf(amount, startsWith(debit_account, '90.01'))) - (sumIf(amount, startsWith(debit_account, '90.02')) - sumIf(amount, startsWith(credit_account, '90.02')))",
                    'label' => 'Валовая прибыль по проводкам (выручка 90.01 минус себестоимость 90.02)',
                    'unit' => 'RUB',
                ],
                'days_count' => [
                    'expression' => 'uniqExact(date)',
                    'label' => 'Дней в периоде',
                    'unit' => 'дн.',
                ],
            ],
            'enumerable' => ['debit_account', 'credit_account', 'organization', 'department'],
        ],

        self::TABLE_SUPPLIER_PAYMENTS => [
            'label' => 'Оплаты контрагентам с расчётного счёта',
            'description' => 'Платёжные документы «Списание с расчётного счёта» бухгалтерской базы со строками по договорам: кому и сколько заплачено, '
                .'по какому договору и с каким назначением платежа. Это безналичные оплаты контрагентам (поставщикам и прочим); наличные расчёты '
                .'и взаиморасчёты из регистра розницы (таблица supplier_settlements) сюда не входят. Бухгалтерская база заполняется с отставанием — '
                .'последние дни периода могут быть пусты: если данных за запрошенные дни нет, скажи об этом, а не о нулевых оплатах. Окно — три месяца.',
            'date_column' => 'date',
            'columns' => [
                'date' => ['type' => 'date', 'label' => 'Дата платежа'],
                'document_id' => ['type' => 'string', 'label' => 'Номер платёжного документа'],
                'supplier' => ['type' => 'string', 'label' => 'Контрагент'],
                'contract' => ['type' => 'string', 'label' => 'Договор'],
                'payment_amount' => ['type' => 'number', 'label' => 'Сумма платежа'],
                'settlement_amount' => ['type' => 'number', 'label' => 'Сумма взаиморасчётов'],
                'vat' => ['type' => 'number', 'label' => 'НДС'],
                'purpose' => ['type' => 'string', 'label' => 'Назначение платежа'],
            ],
            'measures' => [
                'paid_amount' => [
                    'expression' => 'sum(payment_amount)',
                    'label' => 'Сумма оплат',
                    'unit' => 'RUB',
                ],
                'paid_vat' => [
                    'expression' => 'sum(vat)',
                    'label' => 'НДС в оплатах',
                    'unit' => 'RUB',
                ],
                'documents_count' => [
                    'expression' => 'uniqExact(document_id)',
                    'label' => 'Количество платёжных документов',
                    'unit' => 'шт',
                ],
                'suppliers_count' => [
                    'expression' => 'uniqExact(supplier)',
                    'label' => 'Количество контрагентов',
                    'unit' => 'шт',
                ],
            ],
            'enumerable' => ['supplier', 'contract'],
        ],

        self::TABLE_CONTRACTS => [
            'label' => 'Договоры с контрагентами',
            'description' => 'Договоры с контрагентами бухгалтерской базы: срок оплаты в днях (payment_term_days — только там, где срок оплаты установлен, '
                .'payment_term_set = 1), срок действия, сумма договора и признак «закрыт». Это справочник на сегодня, а не оборот за период. '
                .'У договора без установленного срока оплаты срока нет — не называй его нулём дней.',
            'date_column' => null,
            'columns' => [
                'supplier' => ['type' => 'string', 'label' => 'Контрагент'],
                'name' => ['type' => 'string', 'label' => 'Название договора'],
                'number' => ['type' => 'string', 'label' => 'Номер договора'],
                'contract_date' => ['type' => 'date', 'label' => 'Дата договора'],
                'valid_until' => ['type' => 'date', 'label' => 'Действует до'],
                'payment_term_set' => ['type' => 'number', 'label' => 'Срок оплаты установлен (1 — да)'],
                'payment_term_days' => ['type' => 'number', 'label' => 'Срок оплаты, дней'],
                'closed' => ['type' => 'number', 'label' => 'Договор закрыт (1 — да)'],
                'amount' => ['type' => 'number', 'label' => 'Сумма договора'],
            ],
            'measures' => [
                'contracts_count' => [
                    'expression' => 'count()',
                    'label' => 'Количество договоров',
                    'unit' => 'шт',
                ],
                'avg_payment_term_days' => [
                    'expression' => 'if(countIf(payment_term_set = 1) = 0, NULL, avgIf(payment_term_days, payment_term_set = 1))',
                    'label' => 'Средний срок оплаты по договорам, где он установлен',
                    'unit' => 'дн.',
                ],
                'terms_set_count' => [
                    'expression' => 'countIf(payment_term_set = 1)',
                    'label' => 'Договоров с установленным сроком оплаты',
                    'unit' => 'шт',
                ],
                'contracts_amount' => [
                    'expression' => 'sum(amount)',
                    'label' => 'Сумма договоров',
                    'unit' => 'RUB',
                ],
                'suppliers_count' => [
                    'expression' => 'uniqExact(supplier)',
                    'label' => 'Количество контрагентов',
                    'unit' => 'шт',
                ],
            ],
            'enumerable' => ['supplier'],
        ],

        self::TABLE_CASH_SHIFTS => [
            'label' => 'Кассовые смены',
            'description' => 'Смены по магазинам. Счётчики receipts, fiscal_documents и unsent_documents в исследованной выгрузке не заполнены. Нули не подтверждают отсутствие событий. Чеки продаж доступны отдельно в sales.',
            'date_column' => 'date',
            'columns' => [
                'cash_register' => ['type' => 'string', 'label' => 'Касса'],
                'receipts' => ['type' => 'number', 'label' => 'Чеки за смену'],
                'fiscal_documents' => ['type' => 'number', 'label' => 'Фискальные документы'],
                'unsent_documents' => ['type' => 'number', 'label' => 'Неотправленные документы'],
                'date' => ['type' => 'date', 'label' => 'Дата смены'],
                'warehouse' => ['type' => 'string', 'label' => 'Магазин'],
                'shift_number' => ['type' => 'number', 'label' => 'Номер смены'],
                'opened_at' => ['type' => 'datetime', 'label' => 'Открыта'],
                'closed_at' => ['type' => 'datetime', 'label' => 'Закрыта'],
            ],
            'measures' => [
                'receipts' => [
                    'expression' => 'sum(receipts)',
                    'label' => 'Чеки за смену',
                    'unit' => 'шт',
                ],
                'fiscal_documents' => [
                    'expression' => 'sum(fiscal_documents)',
                    'label' => 'Фискальные документы',
                    'unit' => 'шт',
                ],
                'unsent_documents' => [
                    'expression' => 'sum(unsent_documents)',
                    'label' => 'Неотправленные документы',
                    'unit' => 'шт',
                ],
                'shifts_count' => [
                    'expression' => 'count()',
                    'label' => 'Количество смен',
                    'unit' => 'шт',
                ],
                'avg_shift_hours' => [
                    'expression' => "avgIf(dateDiff('minute', opened_at, closed_at), opened_at IS NOT NULL AND closed_at IS NOT NULL AND closed_at > opened_at) / 60",
                    'label' => 'Средняя длительность закрытой смены',
                    'unit' => 'ч',
                ],
            ],
            'enumerable' => ['warehouse'],
        ],

        self::TABLE_CARD_PAYMENTS => [
            'label' => 'Оплаты платёжными картами',
            'description' => 'Агрегат по дням и магазинам. Продажи и возвраты раздельно, без вычитания.',
            'date_column' => 'date',
            'columns' => [
                'date' => ['type' => 'date', 'label' => 'Дата'],
                'warehouse' => ['type' => 'string', 'label' => 'Склад'],
                'sales_amount' => ['type' => 'number', 'label' => 'Продажи по картам'],
                'returns_amount' => ['type' => 'number', 'label' => 'Возвраты по картам'],
                'records' => ['type' => 'number', 'label' => 'Записи регистра'],
            ],
            'measures' => [
                'sales_amount' => [
                    'expression' => 'sum(sales_amount)',
                    'label' => 'Продажи по картам',
                    'unit' => 'RUB',
                ],
                'returns_amount' => [
                    'expression' => 'sum(returns_amount)',
                    'label' => 'Возвраты по картам',
                    'unit' => 'RUB',
                ],
                'records' => [
                    'expression' => 'sum(records)',
                    'label' => 'Записи регистра',
                    'unit' => 'шт',
                ],
            ],
            'enumerable' => ['warehouse'],
        ],

        self::TABLE_CUSTOMER_SETTLEMENTS => [
            'label' => 'Взаиморасчёты с клиентами',
            'description' => 'Записи по дню, магазину и направлению. Движения не показывают остаток долга.',
            'date_column' => 'date',
            'columns' => [
                'date' => ['type' => 'date', 'label' => 'Дата'],
                'warehouse' => ['type' => 'string', 'label' => 'Склад'],
                'movement' => ['type' => 'string', 'label' => 'Движение'],
                'amount' => ['type' => 'number', 'label' => 'Сумма'],
                'records' => ['type' => 'number', 'label' => 'Записи регистра'],
            ],
            'measures' => [
                'incoming_amount' => [
                    'expression' => "sumIf(amount, movement = 'Приход')",
                    'label' => 'Приход по регистру Взаиморасчёты с клиентами',
                    'unit' => 'RUB',
                ],
                'outgoing_amount' => [
                    'expression' => "sumIf(amount, movement = 'Расход')",
                    'label' => 'Расход по регистру Взаиморасчёты с клиентами',
                    'unit' => 'RUB',
                ],
            ],
            'enumerable' => ['warehouse', 'movement'],
        ],

        self::TABLE_DELIVERY_COST => [
            'label' => 'Стоимость поставок в магазины',
            'description' => 'Сумма и количество поставки из склада-источника в магазин. Не использовать для оценки транспортных расходов.',
            'date_column' => 'date',
            'columns' => [
                'date' => ['type' => 'date', 'label' => 'Дата'],
                'warehouse' => ['type' => 'string', 'label' => 'Склад'],
                'source_warehouse' => ['type' => 'string', 'label' => 'Склад-источник'],
                'sku' => ['type' => 'string', 'label' => 'Артикул'],
                'product_name' => ['type' => 'string', 'label' => 'Товар'],
                'category' => ['type' => 'string', 'label' => 'Категория'],
                'quantity' => ['type' => 'number', 'label' => 'Количество'],
                'amount' => ['type' => 'number', 'label' => 'Сумма'],
            ],
            'measures' => [
                'delivery_amount' => [
                    'expression' => 'sum(amount)',
                    'label' => 'Стоимость поставок в магазины',
                    'unit' => 'RUB',
                ],
                'quantity' => [
                    'expression' => 'sum(quantity)',
                    'label' => 'Количество',
                    'unit' => 'ед.',
                ],
            ],
            'enumerable' => ['warehouse', 'source_warehouse', 'category'],
        ],

        self::TABLE_DISCOUNT_CARD_SALES => [
            'label' => 'Продажи по дисконтным картам',
            'description' => 'По дню и товару без магазина. Число карт по строкам не суммируется для подсчёта уникальных карт.',
            'date_column' => 'date',
            'columns' => [
                'date' => ['type' => 'date', 'label' => 'Дата'],
                'sku' => ['type' => 'string', 'label' => 'Артикул'],
                'product_name' => ['type' => 'string', 'label' => 'Товар'],
                'category' => ['type' => 'string', 'label' => 'Категория'],
                'quantity' => ['type' => 'number', 'label' => 'Количество'],
                'amount' => ['type' => 'number', 'label' => 'Сумма'],
                'cards' => ['type' => 'number', 'label' => 'Карт в строке'],
            ],
            'measures' => [
                'discount_sales' => [
                    'expression' => 'sum(amount)',
                    'label' => 'Продажи по дисконтным картам',
                    'unit' => 'RUB',
                ],
                'quantity' => [
                    'expression' => 'sum(quantity)',
                    'label' => 'Количество',
                    'unit' => 'ед.',
                ],
            ],
            'enumerable' => ['category'],
        ],

        self::TABLE_PENDING_SURPLUS_SHORTAGE => [
            'label' => 'Оформление излишков и недостач',
            'description' => 'Движения к оформлению. Единица ресурса не подтверждена. Не трактовать как стоимость или остаток.',
            'date_column' => 'date',
            'columns' => [
                'date' => ['type' => 'date', 'label' => 'Дата'],
                'warehouse' => ['type' => 'string', 'label' => 'Склад'],
                'sku' => ['type' => 'string', 'label' => 'Артикул'],
                'product_name' => ['type' => 'string', 'label' => 'Товар'],
                'category' => ['type' => 'string', 'label' => 'Категория'],
                'movement' => ['type' => 'string', 'label' => 'Движение'],
                'to_acts' => ['type' => 'number', 'label' => 'К оформлению актами'],
                'to_orders' => ['type' => 'number', 'label' => 'К оформлению ордерами'],
            ],
            'measures' => [
                'to_acts' => [
                    'expression' => 'sum(to_acts)',
                    'label' => 'К оформлению актами',
                    'unit' => 'ед. регистра',
                ],
                'to_orders' => [
                    'expression' => 'sum(to_orders)',
                    'label' => 'К оформлению ордерами',
                    'unit' => 'ед. регистра',
                ],
            ],
            'enumerable' => ['warehouse', 'category', 'movement'],
        ],

        self::TABLE_SUPPLIER_ITEMS => [
            'label' => 'Номенклатура поставщика',
            'description' => 'Снимок каталога, дата последнего поступления по позиции. Цены по строкам не складывать.',
            'date_column' => 'last_receipt_date',
            'columns' => [
                'last_receipt_date' => ['type' => 'date', 'label' => 'Последнее поступление'],
                'warehouse' => ['type' => 'string', 'label' => 'Склад'],
                'supplier' => ['type' => 'string', 'label' => 'Поставщик'],
                'sku' => ['type' => 'string', 'label' => 'Артикул'],
                'product_name' => ['type' => 'string', 'label' => 'Товар'],
                'category' => ['type' => 'string', 'label' => 'Категория'],
                'supplier_article' => ['type' => 'string', 'label' => 'Артикул поставщика'],
                'price' => ['type' => 'number', 'label' => 'Цена строки'],
            ],
            'measures' => [
                'sku_count' => [
                    'expression' => 'uniqExact(sku)',
                    'label' => 'Количество артикулов',
                    'unit' => 'шт',
                ],
                'min_price' => [
                    'expression' => 'min(price)',
                    'label' => 'Минимальная цена',
                    'unit' => 'RUB',
                ],
                'max_price' => [
                    'expression' => 'max(price)',
                    'label' => 'Максимальная цена',
                    'unit' => 'RUB',
                ],
            ],
            'enumerable' => ['warehouse', 'category'],
        ],

        self::TABLE_SUPPLIER_ORDERS => [
            'label' => 'Заказы поставщикам',
            'description' => 'Движения регистра по складу и поставщику. Приход и расход считать отдельно.',
            'date_column' => 'date',
            'columns' => [
                'date' => ['type' => 'date', 'label' => 'Дата'],
                'warehouse' => ['type' => 'string', 'label' => 'Склад'],
                'supplier' => ['type' => 'string', 'label' => 'Поставщик'],
                'sku' => ['type' => 'string', 'label' => 'Артикул'],
                'product_name' => ['type' => 'string', 'label' => 'Товар'],
                'category' => ['type' => 'string', 'label' => 'Категория'],
                'movement' => ['type' => 'string', 'label' => 'Движение'],
                'quantity' => ['type' => 'number', 'label' => 'Количество'],
            ],
            'measures' => [
                'incoming_quantity' => [
                    'expression' => "sumIf(quantity, movement = 'Приход')",
                    'label' => 'Приход по регистру Заказы поставщикам',
                    'unit' => 'ед.',
                ],
                'outgoing_quantity' => [
                    'expression' => "sumIf(quantity, movement = 'Расход')",
                    'label' => 'Расход по регистру Заказы поставщикам',
                    'unit' => 'ед.',
                ],
            ],
            'enumerable' => ['warehouse', 'category', 'movement'],
        ],

        self::TABLE_ASSORTMENT => [
            'label' => 'Ассортимент магазинов',
            'description' => 'Ассортиментная матрица: какой товар разрешён к закупке и к продаже в каком магазине. Одна строка — пара «магазин — товар» с '
                .'последним действующим решением и датой его начала. Разрешение (purchases_allowed, sales_allowed) — 1 или 0. Это план ассортимента, '
                .'а не факт продаж и не остаток: «товар в ассортименте» не значит «товар в наличии».',
            'date_column' => 'date',
            'columns' => [
                'date' => ['type' => 'date', 'label' => 'Действует с'],
                'warehouse' => ['type' => 'string', 'label' => 'Магазин'],
                'sku' => ['type' => 'string', 'label' => 'Артикул'],
                'product_name' => ['type' => 'string', 'label' => 'Наименование товара'],
                'category' => ['type' => 'string', 'label' => 'Категория'],
                'purchases_allowed' => ['type' => 'number', 'label' => 'Закупка разрешена (1 — да)'],
                'sales_allowed' => ['type' => 'number', 'label' => 'Продажа разрешена (1 — да)'],
                'price_type' => ['type' => 'string', 'label' => 'Вид цены'],
            ],
            'measures' => [
                'assortment_positions' => [
                    'expression' => 'uniqExact(sku)',
                    'label' => 'Количество товаров в ассортименте',
                    'unit' => 'шт',
                ],
                'sales_allowed_positions' => [
                    'expression' => 'uniqExactIf(sku, sales_allowed = 1)',
                    'label' => 'Количество товаров, разрешённых к продаже',
                    'unit' => 'шт',
                ],
            ],
            'enumerable' => ['category', 'warehouse', 'price_type'],
        ],

        self::TABLE_CURRENT_PRICES => [
            'label' => 'Действующие цены номенклатуры',
            'description' => 'Цены номенклатуры из регистра «Действующие цены»: цена, дата начала действия и объект ценообразования (магазин или вид цены). '
                .'Это установленная цена, а не цена фактической продажи: цена продажи — выручка, делённая на количество, в таблице sales.',
            'date_column' => 'date',
            'columns' => [
                'date' => ['type' => 'date', 'label' => 'Действует с'],
                'pricing_object' => ['type' => 'string', 'label' => 'Объект ценообразования'],
                'sku' => ['type' => 'string', 'label' => 'Артикул'],
                'product_name' => ['type' => 'string', 'label' => 'Наименование товара'],
                'category' => ['type' => 'string', 'label' => 'Категория'],
                'price' => ['type' => 'number', 'label' => 'Цена'],
            ],
            'measures' => [
                'avg_price' => [
                    'expression' => 'avg(price)',
                    'label' => 'Средняя установленная цена',
                    'unit' => 'RUB',
                ],
                'min_price' => [
                    'expression' => 'min(price)',
                    'label' => 'Минимальная установленная цена',
                    'unit' => 'RUB',
                ],
                'max_price' => [
                    'expression' => 'max(price)',
                    'label' => 'Максимальная установленная цена',
                    'unit' => 'RUB',
                ],
                'prices_count' => [
                    'expression' => 'count()',
                    'label' => 'Количество установленных цен',
                    'unit' => 'шт',
                ],
            ],
            'enumerable' => ['category', 'pricing_object'],
        ],
    ];

    /**
     * @return list<string>
     */
    public function tables(): array
    {
        return array_keys(self::TABLES);
    }

    public function hasTable(string $table): bool
    {
        return array_key_exists($table, self::TABLES);
    }

    /**
     * Полное описание таблицы.
     *
     * @return array{
     *     label: string,
     *     description: string,
     *     date_column: string|null,
     *     columns: array<string, array{type: string, label: string}>,
     *     measures: array<string, array{expression: string, label: string, unit: string}>,
     *     enumerable: list<string>
     * }
     */
    public function table(string $table): array
    {
        if (! $this->hasTable($table)) {
            throw InvalidAnalyticsQueryException::unknownTable($table, $this->tables());
        }

        // «RUB» в описании таблиц — признак «деньги», а не валюта: какая она, зависит
        // от подключённой базы (и её может не быть). Единицу решает настройка.
        $definition = self::TABLES[$table];
        $definition['measures'] = array_map(
            static fn (array $measure): array => $measure['unit'] === 'RUB'
                ? [...$measure, 'unit' => Currency::connected() ?? '']
                : $measure,
            $definition['measures'],
        );

        return $definition;
    }

    /**
     * Полное имя таблицы с базой данных.
     */
    public function qualifiedName(string $table): string
    {
        $this->table($table);

        $database = (string) config('services.clickhouse.database', 'analytics');

        return "{$database}.{$table}";
    }

    public function dateColumn(string $table): ?string
    {
        return $this->table($table)['date_column'];
    }

    /**
     * @return array<string, array{type: string, label: string}>
     */
    public function columns(string $table): array
    {
        return $this->table($table)['columns'];
    }

    public function hasColumn(string $table, string $column): bool
    {
        return array_key_exists($column, $this->columns($table));
    }

    /**
     * Производный отбор таблицы (см. derived_filters): условие, которого нет колонкой.
     *
     * @return array{type: string, label: string, sql: string}|null
     */
    public function derivedFilter(string $table, string $name): ?array
    {
        return $this->table($table)['derived_filters'][$name] ?? null;
    }

    public function columnType(string $table, string $column): string
    {
        $derived = $this->derivedFilter($table, $column);

        if ($derived !== null) {
            return $derived['type'];
        }

        if (! $this->hasColumn($table, $column)) {
            throw InvalidAnalyticsQueryException::unknownColumn(
                $column,
                $table,
                array_keys($this->columns($table)),
            );
        }

        return $this->columns($table)[$column]['type'];
    }

    /**
     * @return array<string, array{expression: string, label: string, unit: string}>
     */
    public function measures(string $table): array
    {
        return $this->table($table)['measures'];
    }

    public function hasMeasure(string $table, string $measure): bool
    {
        return array_key_exists($measure, $this->measures($table));
    }

    /**
     * SQL-выражение показателя.
     */
    public function measureExpression(string $table, string $measure): string
    {
        if (! $this->hasMeasure($table, $measure)) {
            throw InvalidAnalyticsQueryException::unknownMeasure(
                $measure,
                $table,
                array_keys($this->measures($table)),
            );
        }

        return $this->measures($table)[$measure]['expression'];
    }

    /**
     * Складывается ли показатель по строкам.
     *
     * Выручку позиций можно сложить и получить выручку отбора, а вот
     * рентабельность — нет: доля от суммы долей не считается. Признак нужен
     * там, где показатель сравнивается с итогом по всей выборке, — например
     * при отсечении несущественных позиций по доле в обороте.
     *
     * Признак выводится из самого выражения: деление в нём и означает
     * отношение. Отдельного поля в описании показателя нет намеренно —
     * его пришлось бы поддерживать вручную для двух десятков показателей,
     * и рассогласование с выражением осталось бы незамеченным.
     *
     * Это ответ на вопрос «не отношение ли это» (порог доли, «выше среднего»). Можно ли складывать строки разреза
     * в итог, решает `SemanticLayer::isAdditive` с учётом разреза: счётчик уникальных не отношение, но по категориям
     * не складывается (DATA-016).
     */
    public function isAdditiveMeasure(string $table, string $measure): bool
    {
        return ! str_contains($this->measureExpression($table, $measure), '/');
    }

    /**
     * @return array{expression: string, label: string, unit: string}
     */
    public function measure(string $table, string $measure): array
    {
        $this->measureExpression($table, $measure);

        return $this->measures($table)[$measure];
    }

    /**
     * Допустимые разрезы: колонки таблицы плюс разрезы по времени,
     * если у таблицы есть колонка с датой.
     *
     * @return array<string, string> имя разреза => SQL-выражение
     */
    public function dimensions(string $table): array
    {
        $dimensions = [];

        foreach ($this->columns($table) as $name => $definition) {
            // Числовые колонки не годятся как разрез: группировка по выручке
            // с точностью до копейки не несёт смысла и раздувает результат.
            if ($definition['type'] !== 'number') {
                $dimensions[$name] = $name;
            }
        }

        $dateColumn = $this->dateColumn($table);

        if ($dateColumn !== null) {
            foreach (self::TIME_GRAINS as $grain => $template) {
                $dimensions[$grain] = str_replace(':column', $dateColumn, $template);
            }
        }

        return $dimensions;
    }

    public function hasDimension(string $table, string $dimension): bool
    {
        return array_key_exists($dimension, $this->dimensions($table));
    }

    /**
     * SQL-выражение разреза.
     */
    public function dimensionExpression(string $table, string $dimension): string
    {
        $dimensions = $this->dimensions($table);

        if (! array_key_exists($dimension, $dimensions)) {
            throw InvalidAnalyticsQueryException::unknownDimension(
                $dimension,
                $table,
                array_keys($dimensions),
            );
        }

        return $dimensions[$dimension];
    }

    /**
     * Колонки, значения которых можно безопасно перечислить целиком
     * (низкая кардинальность): категории, склады, статусы.
     *
     * @return list<string>
     */
    public function enumerableColumns(string $table): array
    {
        return $this->table($table)['enumerable'];
    }

    /**
     * @return list<string>
     */
    public function timeGrains(): array
    {
        return array_keys(self::TIME_GRAINS);
    }
}
