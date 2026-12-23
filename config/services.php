<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Какая языковая модель отвечает в чате
    |--------------------------------------------------------------------------
    |
    | ollama    — локальная модель на этой машине (данные не покидают сервер).
    | anthropic — облачная модель Claude: данные, которые инструменты вернули
    |             модели (результаты запросов к витрине), уходят на серверы
    |             Anthropic. Нужен ключ ANTHROPIC_API_KEY.
    | openai    — облачная модель OpenAI (GPT): то же самое, данные уходят на серверы
    |             OpenAI. Нужен ключ OPENAI_API_KEY.
    |
    | Векторизация для базы знаний в любом случае идёт через Ollama
    | (nomic-embed-text): у облачного API своих эмбеддингов нет.
    |
    */
    'llm' => [
        'driver' => env('LLM_DRIVER', 'ollama'),

        // Может ли пользователь выбирать модель в чате (локальная / облачная). false — отвечает только
        // модель из LLM_DRIVER. Облачный пункт появляется в списке, лишь если для него задан ключ.
        'allow_switch' => (bool) env('LLM_ALLOW_SWITCH', true),

        // Модели, которых нет в списке чата: названия через запятую. Драйверы и ключи остаются на месте —
        // чтобы вернуть модель, уберите её отсюда. Если скрыта модель из LLM_DRIVER, по умолчанию отвечает
        // первая из оставшихся. Без gpt-6-luna нет поиска в интернете: он есть только у моделей OpenAI.
        'hidden_models' => array_values(array_filter(array_map('trim', explode(',', (string) env('LLM_HIDDEN_MODELS', 'qwen3.5:9b,gpt-6-luna'))))),

        // Имена покупателей из заказов уходят облачной модели номерами («Покупатель №N»), а в ответе возвращаются именами.
        // Отключать можно только при договорённости с провайдером о передаче персональных данных.
        'mask_customer_names' => (bool) env('LLM_MASK_CUSTOMER_NAMES', true),

        // Подсказки о сильных сторонах моделей в списке чата: по названию модели, затем по виду (local / cloud).
        // Основаны на замерах на 50 сложных вопросах: gpt-6-luna отвечает вдвое быстрее (медиана 7–9 с против 14 с),
        // gpt-6.1-sol заметно устойчивее, когда вопрос приходится разбирать самой модели без подготовленного плана.
        // Выбор остаётся за человеком: автоматически модель не подбирается.
        'hints' => [
            'local' => 'Данные остаются на сервере. Подходит для коротких вопросов по базе; не ищет в интернете, рекомендации проще.',
            'cloud' => 'Облачная модель: результаты расчётов по базе уходят на серверы провайдера (имена покупателей — под номерами).',
            'claude-sonnet-5-6' => 'Claude Sonnet 5.6 для составных вопросов, сравнений и анализа данных. Результаты расчётов отправляются в Anthropic.',
            'claude-haiku-5-5' => 'Claude Haiku 5.5 для коротких запросов, списков и сводок. Результаты расчётов отправляются в Anthropic.',
            'gpt-6-luna' => 'Быстрее: обычные вопросы по базе — цифры, списки, сравнения. Умеет искать в интернете для рекомендаций.',
            'gpt-6.1-sol' => 'Медленнее, но устойчивее на нестандартных формулировках и сложных вопросах. Умеет искать в интернете для рекомендаций.',
        ],
    ],

    'anthropic' => [
        // Ключ берётся из консоли Anthropic и кладётся ТОЛЬКО в .env на сервере.
        'api_key' => env('ANTHROPIC_API_KEY'),
        'base_url' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com'),

        // claude-sonnet-5-6 — основной выбор; claude-haiku-5-5 — в ~20 раз дешевле,
        // его стоит сравнить на своих вопросах (php artisan agent:evaluate).
        // Opus 5.5 для этой задачи избыточен и не отключает размышления (см. ниже).
        'model' => env('ANTHROPIC_MODEL', 'claude-sonnet-5-6'),
        'models' => array_values(array_filter(array_map('trim', explode(',', (string) env('ANTHROPIC_MODELS', ''))))),

        // Предел длины ответа. Ответы агента короткие: 4096 с большим запасом.
        'max_tokens' => (int) env('ANTHROPIC_MAX_TOKENS', 4096),

        'timeout' => (int) env('ANTHROPIC_TIMEOUT', 120),

        // Повторов при 429/5xx/529 (перегрузка) до первого байта ответа.
        'retries' => (int) env('ANTHROPIC_RETRIES', 2),

        // Глубина рассуждений: low | medium | high. medium выбран ради точности запросов
        // к данным; low дешевле и быстрее, high — дороже и медленнее.
        'effort' => env('ANTHROPIC_EFFORT', 'medium'),

        // Размышления модели.
        //
        // История диалога здесь хранится без блоков размышлений, поэтому там, где
        // модель позволяет, размышления выключены:
        //   auto          — по модели: Sonnet 5.5 → between_tools, Haiku 5.5 → disabled,
        //                   остальным ничего не передаётся (Sonnet 5.6 думает всегда)
        //   omit | disabled | between_tools | adaptive — принудительно; модели, думающей
        //                   всегда, выключение не передаётся (API ответил бы 400)
        'thinking' => env('ANTHROPIC_THINKING', 'auto'),

        // Запас сверх max_tokens для моделей, думающих всегда: размышления считаются
        // в тот же предел, и короткий ответ иначе пришёл бы обрезанным.
        'thinking_reserve' => (int) env('ANTHROPIC_THINKING_RESERVE', 8000),

        // Серверный запасной ответ, если модель отклонила запрос классификатором
        // безопасности (редкость для данных магазина). auto — включён для Sonnet/Opus/Fable,
        // у Haiku такой возможности нет. Если API отвечает 400 про fallbacks — поставьте false.
        'refusal_fallback' => env('ANTHROPIC_REFUSAL_FALLBACK', 'auto'),
    ],

    'openai' => [
        // Ключ берётся в кабинете OpenAI и кладётся ТОЛЬКО в .env на сервере.
        'api_key' => env('OPENAI_API_KEY'),
        'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),

        // Какие модели доступны ключу, видно в ответе GET /v1/models. Проверено живым запросом:
        // gpt-6-luna принимает max_completion_tokens и reasoning_effort, но не temperature и не max_tokens.
        'model' => env('OPENAI_MODEL', 'gpt-6-luna'),

        // Модели, из которых выбирают в чате (через запятую); первая — основная, она же OPENAI_MODEL.
        'models' => array_values(array_filter(array_map('trim', explode(',', (string) env('OPENAI_MODELS', env('OPENAI_MODEL', 'gpt-6-luna')))))),

        // Модели, которые зовутся через API Responses (/v1/responses). gpt-6.1-sol в Chat Completions не умеет вызывать
        // инструменты вовсе: с рассуждением нельзя, а режим «без рассуждений» она не поддерживает. Проверено живыми запросами.
        'responses_models' => array_values(array_filter(array_map('trim', explode(',', (string) env('OPENAI_RESPONSES_MODELS', 'gpt-6.1-sol'))))),

        // Предел длины ответа вместе с рассуждениями модели.
        'max_tokens' => (int) env('OPENAI_MAX_TOKENS', 4096),

        'timeout' => (int) env('OPENAI_TIMEOUT', 120),

        // Повторов при 429/5xx и обрыве соединения до первого байта ответа.
        'retries' => (int) env('OPENAI_RETRIES', 2),

        // Глубина рассуждений без инструментов: none | low | medium | high (с инструментами всегда none).
        // Для маршрутизации вызовов
        // инструментов и пересказа готовых чисел хватает low; выше — дороже и медленнее.
        'reasoning_effort' => env('OPENAI_REASONING_EFFORT', 'low'),
    ],

    'ollama' => [
        'base_url' => env('OLLAMA_URL', env('OLLAMA_BASE_URL', 'http://localhost:11434')),
        'model' => env('OLLAMA_MODEL', 'qwen3.5:9b'),
        'embedding_model' => env('OLLAMA_EMBEDDING_MODEL', 'nomic-embed-text'),

        // Скрытые рассуждения «думающей» модели выключены: они расходуют
        // время и бюджет токенов, а на ограниченной длине съедали ответ
        // целиком — content приходил пустым. Включается переменной окружения,
        // если понадобится сравнить поведение.
        'think' => filter_var(env('OLLAMA_THINK', false), FILTER_VALIDATE_BOOL),

        // Нестримовый вызов отдаёт ответ только после того, как модель
        // сгенерирует его целиком, поэтому 30 секунд ему не хватает:
        // локальная 9B с вызовом инструментов не укладывается, и запрос
        // рвётся по таймауту, ничего не успев вернуть.
        'timeout' => (int) env('OLLAMA_TIMEOUT', 120),

        // Векторизация коротких строк — операция на секунды, и долгое
        // ожидание здесь только маскирует недоступность сервиса.
        'embedding_timeout' => (int) env('OLLAMA_EMBEDDING_TIMEOUT', 30),

        // Окно внимания модели.
        //
        // Раньше было зашито числом 8192 в двух местах драйвера. Установленная
        // qwen3.5:9b держит 262 144 токена — то есть использовалось три
        // процента её возможностей, и упирались в это окно как раз длинные
        // выдачи инструментов: они вытесняли из внимания сам вопрос, и модель
        // отвечала «у меня нет данных» при успешном вызове.
        //
        // Поднимать это число вслепую нельзя, и потому оно здесь настройкой,
        // а не увеличенной константой. Окно оплачивается видеопамятью:
        // KV-кэш живёт рядом с весами модели, и на карте, где веса занимают
        // почти всю память, слишком большое окно вытеснит часть слоёв в RAM.
        // Тогда ответ станет не полнее, а в разы медленнее — и упрётся
        // в таймаут, потеряв уже готовый текст целиком.
        //
        // Значение по умолчанию выбрано замером на RTX 4060 (8 ГБ) — см.
        // OLLAMA_NUM_CTX в .env.example. На другой карте его следует
        // перемерить, а не унаследовать.
        'num_ctx' => (int) env('OLLAMA_NUM_CTX', 8192),

        // Предел длины ответа модели.
        //
        // Ollama ждёт num_predict; ключ max_tokens она молча игнорирует.
        // Значение живёт здесь, потому что нужно обеим веткам драйвера:
        // потоковая его вовсе не передавала, и ограничение длины в живом
        // чате не действовало — а именно живой чат и упирался в таймаут
        // на длинных перечнях.
        'max_tokens' => (int) env('OLLAMA_MAX_TOKENS', 2048),
    ],

    'clickhouse' => [
        'host' => env('CLICKHOUSE_HOST', 'localhost'),
        'port' => env('CLICKHOUSE_PORT', 8123),
        'username' => env('CLICKHOUSE_USERNAME', 'default'),
        'password' => env('CLICKHOUSE_PASSWORD', ''),
        'database' => env('CLICKHOUSE_DATABASE', 'analytics'),

        // Отдельная учётная запись для запросов от инструментов агента.
        // Её следует завести в ClickHouse с профилем readonly, чтобы запрет
        // на запись держался на стороне СУБД, а не только в коде приложения.
        // Если не задана — используется основная (запрет обеспечивают
        // ReadOnlyQueryGuard и настройка readonly=2 в самом запросе).
        'readonly_username' => env('CLICKHOUSE_READONLY_USERNAME'),
        'readonly_password' => env('CLICKHOUSE_READONLY_PASSWORD'),

        // Лимиты ресурсов для аналитических запросов агента.
        //
        // Пределы рассчитаны на промышленный объём, а не на тестовый.
        // Замер на 5,07 млн строк: полный скан — 0,33 с, разрез
        // «товар × склад» за 90 дней — 0,25 с. На сорока супермаркетах
        // с настоящей плотностью чеков (1 500 в день против 81 в тестовом
        // наборе) это ~330 млн строк, то есть в 65 раз больше: полная
        // история читается около 20 с, годовое окно — около 110 млн строк.
        // Прежние 15 с и 50 млн строк отклонили бы оба запроса, причём
        // пользователь увидел бы «витрина недоступна» при исправной витрине.
        'max_execution_time' => (int) env('CLICKHOUSE_MAX_EXECUTION_TIME', 30),
        // Предел числа строк в ответе. Десять тысяч оказались ниже законной
        // потребности: ABC/XYZ-анализ читает ряд «позиция × период» и на
        // реальном ассортименте просит три десятка тысяч строк. Защита от
        // неудачного запроса держится на max_execution_time и max_rows_to_read,
        // а этот предел лишь ограничивает объём ответа.
        'max_result_rows' => (int) env('CLICKHOUSE_MAX_RESULT_ROWS', 200000),
        'max_rows_to_read' => (int) env('CLICKHOUSE_MAX_ROWS_TO_READ', 800000000),

        // Предел памяти на запрос — тот ограничитель, которого не хватало.
        //
        // Число прочитанных строк защищает от неудачного отбора, но не от
        // точного агрегата: uniqExact и quantileExact держат в памяти все
        // значения, и на 65 млн чеков это гигабайты. Строк при этом читается
        // столько же, сколько при обычной сумме, — счётчик строк такую
        // нагрузку не видит вовсе.
        //
        // Четыре гигабайта: запрос, которому нужно больше, почти наверняка
        // считает точный агрегат по всей истории, и остановить его лучше
        // отказом, чем нехваткой памяти на всём сервере.
        'max_memory_usage' => (int) env('CLICKHOUSE_MAX_MEMORY_USAGE', 4294967296),
    ],

    'one_c' => [
        'base_url' => env('ONE_C_BASE_URL', 'http://localhost/1c/hs'),
        'username' => env('ONE_C_USERNAME', 'exchange'),
        'password' => env('ONE_C_PASSWORD', ''),
        'test_path' => env('ONE_C_TEST_PATH', ''),
        'test_method' => env('ONE_C_TEST_METHOD', 'GET'),
        'odata_url' => env('ONE_C_ODATA_URL', 'http://localhost/1c/odata/standard.odata'),
        'departments_endpoint' => env('ONE_C_DEPARTMENTS_ENDPOINT', 'Catalog_Departments'),
        'entity_endpoints' => [
            'stock' => env('ONE_C_STOCK_ENDPOINT', 'Register_StockBalances'),
            'sales' => env('ONE_C_SALES_ENDPOINT', 'Document_Sales'),
            'documents' => env('ONE_C_DOCUMENTS_ENDPOINT', 'Document_Invoices'),
            'employees' => env('ONE_C_EMPLOYEES_ENDPOINT', 'Catalog_Employees'),
        ],
        'entity_department_fields' => [
            'stock' => env('ONE_C_STOCK_DEPARTMENT_FIELD', 'Department'),
            'sales' => env('ONE_C_SALES_DEPARTMENT_FIELD', 'Department'),
            'documents' => env('ONE_C_DOCUMENTS_DEPARTMENT_FIELD', 'Department'),
            'employees' => env('ONE_C_EMPLOYEES_DEPARTMENT_FIELD', 'Department'),
        ],
    ],

    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN', ''),
        'bot_username' => env('TELEGRAM_BOT_USERNAME', ''),
        'webhook_url' => env('TELEGRAM_WEBHOOK_URL', ''),
    ],
];
