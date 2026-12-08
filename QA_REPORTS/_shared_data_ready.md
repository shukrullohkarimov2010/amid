# Тестовые данные для проверки чата (Агент A, 2026-11-16)

Статус: **MySQL-часть готова. ClickHouse-часть БЛОКИРОВАНА** — на машине нет ClickHouse
(Docker Desktop удалён, служба WSL остановлена и дистрибутивов WSL нет; `localhost:8123` не отвечает).
Бизнес-вопросы чата (выручка, остатки, ABC и т. д.) читают **витрину в ClickHouse**, а не MySQL напрямую,
поэтому чат на этих данных отвечает честным «Источник данных временно недоступен». Установка ClickHouse
не выполнялась (запрещено заданием) — нужно решение пользователя (см. внизу).

## Что создано (всё новое; `amid-ai` и чужие схемы не тронуты)

| Объект | Имя | Назначение |
|---|---|---|
| Схема бизнес-данных («подключённая база 1С») | `distributor_warehouse_test` @ 127.127.126.26:3306 | Источник для ETL в ClickHouse и для `search_products_live` |
| Учётка чтения | `qa_dw_reader` | `SELECT` только на `distributor_warehouse_test` (проверено: запись, DROP, чужие схемы отклоняются) |
| Служебная схема приложения для тестов | `amid_ai_qa` | Полные миграции + сидер ролей (копия структуры `amid-ai`, без реальных данных) |
| Учётка приложения | `qa_app` | Права ТОЛЬКО на `amid_ai_qa` (проверено: `amid-ai`, `bagisto` недоступны; в списке схем видна только своя) |

Пароли: `storage/app/qa/_creds.env` (каталог закрыт от веба). В отчёты не копируются.

### Таблицы `distributor_warehouse_test` (генератор: `scripts/create_supermarkets_mysql.php`, seed 20261116)

| Таблица | Строк | Колонки |
|---|---:|---|
| `Catalog_Nomenclature` | 1 505 | Ref_Key (PK), Code (UNI), Description, Category, Unit, Price decimal(12,2), IsFolder |
| `Catalog_Departments` | 4 | Ref_Key (PK), Code, Description |
| `Catalog_Stores` | 38 (36 магазинов + 2 РЦ) | Ref_Key (PK), Code, Description (UNI), City, Format, Area_M2, Opened, IsDistributionCenter |
| `Register_StockBalances` | 49 146 | Id (PK), Nomenclature_Key, Warehouse, Quantity decimal(12,3), Period |
| `Document_SalesLines` | 323 259 | Id (PK), Period, Code, Description, Category, Warehouse, Document_Number, Quantity, Amount, Cost |

Период продаж: **2026-09-17 … 2026-11-15** (60 дней), выручка 266 435 639,07, себестоимость 195 427 751,42,
складов с продажами: 36, 18 категорий. Данные свежие (на дату аудита), не «92 дня назад».
Статусов, NULL-колонок и дубликатов артикулов в схеме нет (генератор их не создаёт; `Code` уникален).

## Как включить данные в чат (без правки `.env` и без записи в `amid-ai`)

```bash
# Git Bash, из корня проекта. Подменяет окружение процесса, .env не трогает.
. scripts/qa_env.sh                # DB_DATABASE=amid_ai_qa, DB_USERNAME=qa_app, DB_PASSWORD=***
php artisan migrate --force        # уже выполнено; идемпотентно
php artisan db:seed --force        # уже выполнено
php scripts/qa_seed_app.php        # уже выполнено: пользователи по ролям + активная запись one_c_settings
```

`qa_seed_app.php` создал в **amid_ai_qa** запись `one_c_settings` (sql_driver=mysql, база
`distributor_warehouse_test`, пользователь `qa_dw_reader`) и пользователей (пароль у всех `QaPassw0rd!2026`,
почта подтверждена): `qa-admin@`, `qa-client@`, `qa-client2@`, `qa-marketer@`, `qa-finance@`, `qa-category@example.test`.

Веб-сервер на QA-схеме (чтобы открывать в браузере, не трогая реальную базу):

```bash
. scripts/qa_env.sh && php artisan serve --port=8001   # вход: qa-admin@example.test
```

Проверка соответствия схемы ETL: `php artisan etl:mysql-inspect` (под QA-окружением) —
«Соответствие сходится — выгрузку можно запускать».

## Запуск чата из CLI

```bash
. scripts/qa_env.sh
php scripts/ask.php "вопрос 1" "вопрос 2"      # потоковый путь, как в браузере; печатает инструменты и ответ
php scripts/qa_ask.php [--user=почта] [--out=файл.jsonl] "вопрос"   # протокол: инструменты с аргументами и результатами, ответ, время
```

LLM: OpenAI из `.env` (`LLM_DRIVER=openai`). Один вопрос при недоступной витрине занимает ~100 с (см. отчёт).

## Что нужно, чтобы бизнес-вопросы заработали (БЛОКЕР, решение пользователя)

1. Поднять ClickHouse (24.x) на `localhost:8123` (Docker Desktop или WSL2 + `scripts/clickhouse-wsl-setup.sh`).
2. Под QA-окружением: `CLICKHOUSE_*` из `.env` либо отдельная тестовая база ClickHouse; затем
   `php artisan etl:mysql-to-clickhouse --full` (читает `distributor_warehouse_test` через `qa_dw_reader`)
   либо `php artisan testdata:load --fresh` (напрямую, без MySQL).
3. `php artisan analytics:preflight --skip-1c` должен показать «Контур готов».

До этого момента для виджетов доступны только: данные из MySQL напрямую (эталонные SQL),
режим `search_products_live` (поиск товара в `distributor_warehouse_test`) и сообщения об ошибке источника.

## Дополнительно (проверено)

- Эталонные значения (независимые SQL к `distributor_warehouse_test`): `php scripts/qa_oracle.php`
  (после `. scripts/qa_env.sh`). Например: выручка за октябрь 2026 = 137 922 783,97; чеков 31 429; MILK-00001 — «Простокваша «Сыроварня Вязьма» 930 мл», цена 88,90.
- Что планировщик построит для вопроса без ClickHouse и без LLM: `php scripts/qa_plan_probe.php файл_вопросов.txt`.
- Веб-сервер на QA-схеме: `. scripts/qa_env.sh && php artisan serve --port=8001` (порт 8000 занят другим процессом).
  Токены Sanctum для API лежат в `storage/app/qa/_tokens.json`.
- Реально работает без ClickHouse: поиск товара по коду/названию в MySQL (`search_products_live`),
  уточняющие вопросы по найденному товару, отказы политики (запись, раскрытие промпта), честное «источник недоступен».
- Агенту B для проверки виджетов на данных: без ClickHouse виджеты строятся только из результатов инструментов, а их
  без витрины нет — используйте фикстуры или поднимите ClickHouse (см. выше).
