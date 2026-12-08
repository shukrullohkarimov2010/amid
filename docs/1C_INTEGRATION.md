# Интеграция с 1С:Предприятие

## ТЗ v2.1 — Раздел 6.3

### Схема подключения

```
1С (на стороне Заказчика)
    │
    ├── HTTP-сервисы (реалтайм)
    │   └── /1c/hs/{service}/{method}
    │
    └── OData (витрина данных)
        └── /1c/odata/standard.odata
                │
                ▼
           ClickHouse (ETL ночная выгрузка)
                │
                ▼
           AI-ассистент (LLM + Tools)
```

### 1. Настройка HTTP-сервисов в 1С

#### Создание HTTP-сервиса "Exchange"

1. Откройте конфигуратор 1С
2. Создайте HTTP-сервис "Exchange" (Имя: `Exchange`)
3. Добавьте методы:

**Метод "search" (поиск номенклатуры)**
```bsl
// Exchange.search
Запрос = Новый Запрос;
Запрос.Текст = "
    ВЫБРАТЬ
        Номенклатура.Ссылка КАК Ссылка,
        Номенклатура.Наименование КАК Наименование,
        Номенклатура.Артикул КАК Артикул,
        Номенклатура.Категория КАК Категория
    ИЗ
        Справочник.Номенклатура КАК Номенклатура
    ГДЕ
        Номенклатура.Наименование СОДЕРЖИТ &query
        ИЛИ Номенклатура.Артикул СОДЕРЖИТ &query
";
```

**Метод "stock" (остатки)**
```bsl
// Exchange.stock
// bySku, byWarehouse, all
```

**Метод "analytics" (продажи)**
```bsl
// Exchange.analytics
// sales, topProducts
```

**Метод "orders" (заказы)**
```bsl
// Exchange.orders
// status, list
```

### 2. Настройка OData

OData включён по умолчанию в 1С:Предприятие. Убедитесь что:
- Публикация OData включена в администрировании
- Пользователь имеет права на чтение справочников
- URL: `http://server/1c/odata/standard.odata`

### 3. Конфигурация .env

```env
# 1C HTTP Service
ONE_C_BASE_URL=http://1c.company.ru/hs
ONE_C_USERNAME=exchange
ONE_C_PASSWORD=secure_password

# 1C OData
ONE_C_ODATA_URL=http://1c.company.ru/odata/standard.odata

# ClickHouse
CLICKHOUSE_HOST=clickhouse
CLICKHOUSE_PORT=8123
CLICKHOUSE_USERNAME=default
CLICKHOUSE_PASSWORD=
CLICKHOUSE_DATABASE=analytics
```

### 4. Проверка подключения

```bash
# Проверить подключения
php artisan check:1c-connection

# Запустить ETL вручную
php artisan etl:1c-to-clickhouse

# Проверить через API
curl http://localhost/api/v1/integrations
```

### 5. Расписание (cron)

ETL запускается автоматически:
- Ежедневно в 03:00 — инкрементальная выгрузка
- Воскресенье в 04:00 — полная перезагрузка

### 6. Таблицы ClickHouse

После первого запуска создаются:
- `analytics.nomenclature` — справочник товаров
- `analytics.stock` — остатки на складах
- `analytics.sales` — продажи
- `analytics.orders` — заказы

### 7. Безопасность

- HTTP-сервис использует Basic Auth
- Данные передаются по HTTPS (рекомендуется)
- ClickHouse доступен только из Docker-сети
- Логирование всех запросов (ТЗ 5.2 — S5)