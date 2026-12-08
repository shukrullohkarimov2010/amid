# Отчёт Агента D: страницы ролей и админки (2026-11-16)

## Что передано Агенту E, что осталось мне
- Передано E по сообщению координатора: `admin/one-c/index.blade.php`, `admin/one-c/_mart.blade.php`, `shared/**`, `marketer.blade.php`.
  До получения сообщения я уже успел переработать их под новую дизайн-систему (шапка `x-page.header`, карточки, формы `.input/.label`,
  алерты, таблица истории, скелетон в панели витрины, `shared/index` с пустыми состояниями; `shared/show` — только оболочка,
  встроенный JS и id/классы чата не менялись). Они в рабочем состоянии, пройдены браузерным обходом (без ошибок консоли и без
  горизонтальной прокрутки), но визуально E их не проверял — прошу E довести.
- Осталось мне и сделано: `dashboard`, `analytics`, `category-manager`, `client`, `financial-analyst`, `admin/dashboard`, `admin/users/{index,create,edit,show}`,
  компоненты `components/page/*`.

## Страница -> роль -> блоки -> источник данных
| Страница | Роли | Блоки | Данные |
|---|---|---|---|
| `/dashboard` (dashboard) | admin (остальных контроллер перенаправляет в их кабинет) | 4 карточки показателей, быстрые действия (чат, аналитика, пользователи, 1С, админка, переданные), «Защита данных», плитки рабочих мест 4 ролей, последние запросы | `$stats`, `$recentQueries` |
| `/workspace/category-manager` | category-manager (+admin) | 3 карточки, сценарии для чата, порядок работы, мои последние запросы | `$userQueriesToday`, `$documentsCount`, `$recentQueries` |
| `/workspace/client` | client (+admin) | 3 карточки, быстрый старт, подсказка «что можно найти», мои запросы | те же |
| `/workspace/financial-analyst` | financial-analyst (+admin) | 3 карточки, рабочий процесс (аналитика + чат), порядок проверки цифр, мои запросы | те же |
| `/workspace/marketer` | marketer (+admin) | (выполнено до перераспределения, у E) | те же |
| `/analytics` | admin, marketer, financial-analyst | 4 карточки, столбчатый график запросов за 7 дней (без JS, с тултипами), итоги периода, журнал, график среднего времени ответа по дням | `$metrics`, `$dailyQueries` (total, avg_time), `$recentQueries` |
| `/admin` | admin | 4 карточки, пользователи и роли (8), отделы с числом пользователей, таблица журнала обращений | `$stats`, `$users`, `$departments`, `$requests` |
| `/admin/users` | admin | таблица (на 375 px — карточки-строки), роль по-русски, бейдж «Это вы», иконки действий, модальное подтверждение удаления, пагинация | `$users` (paginate 20) |
| `/admin/users/create`, `/{id}/edit` | admin | общая форма `x-page.user-form` (разделы «Учётная запись», «Доступ», «Пароль»), памятка «Что даёт роль» | `$roles`, `$departments`, `$user` |
| `/admin/users/{id}` | admin | карточка профиля, строки сведений, действия, Telegram | `$user` |
| `/one-c`, `/shared`, `/shared/{id}` | у E (см. выше) | | |

Честные состояния: где данных нет — `x-page.empty` (пустой журнал, нет пользователей, нет отделов, график без данных «За этот период данных нет»). Чисел не придумывалось.

## Что нового в UX
- Слаги ролей (`category-manager`) в интерфейсе заменены русскими подписями (`WorkspaceRole::label()`), источник ответа в журнале — словом («Из кэша», «Ответ модели», «Правила доступа», «Уточнение», «Ошибка»; неизвестные — как есть).
- Системный `confirm()` при удалении пользователя заменён на `<x-modal>`; отправляет по-прежнему собственная форма DELETE строки (`@csrf/@method`, маршрут не менялись).
- Пагинация на русском (`x-page.pagination`; стандартный вид Laravel выводил английские «Showing…» — в `lang/ru.json` перевода нет).
- Анимация столбцов — только `motion-safe`.

## Новые файлы (`resources/views/components/page/`)
icon, header, stat, section, alert, empty, action-tile, query-list, role-badge, avatar, column-chart, pagination, delete-user-modal, user-form, role-guide.
Не переименовывать и не удалять (используются мной и E).

## Изменённые файлы
Blade: `dashboard`, `analytics`, `category-manager`, `client`, `financial-analyst`, `marketer`, `admin/dashboard`, `admin/users/{index,create,edit,show}`, `admin/one-c/{index,_mart}`, `shared/{index,show}`, `components/page/*`.
Скрипты QA (новые): `scripts/qa_frontend/role_pages.mjs` (обход ролей на 4 ширинах + закрытые страницы), `scripts/qa_frontend/users_flow.mjs` (создание -> ошибка валидации -> удаление через модалку), `scripts/qa_frontend/seed_ui_data.php` (наполняет только схему `amid_ai_qa`, отказывается работать в другой).
**PHP-файлы приложения не менялись** (контроллеры, сервисы, модели, миграции, роуты, middleware, API, БД — не тронуты; реальная БД `amid-ai` и `.env` не использовались; запись только в QA-схему `amid_ai_qa`).

## Проверка (что реально запускалось)
- `npm run build` — проходит.
- Pest узко: RoleAccess, OneC*, ConversationExport, InlineScriptsParse, PanelSpeaksRussian, AuthSurface, Profile, Authentication — 147 passed.
- Полный `php artisan test --compact` — результат ниже в разделе «Полный прогон».
- Браузер (Chrome CDP, QA-схема, порт 8002): вход под admin, client, marketer на 1440/1024/768/375; category-manager и financial-analyst на 1440/375. Консоль без ошибок, сетевых ошибок нет. Горизонтальная прокрутка была одна: `/admin/users` на 1024 (скрытый `sr-only` в заголовке таблицы) — исправлено, на 375 перестроено в карточки-строки. После правок повторно прогнаны `users_flow.mjs` (все проверки OK) и роли category-manager/financial-analyst; полный повтор admin/client/marketer на всех 4 ширинах после последних правок не делался.
- Права: client, category-manager, marketer, financial-analyst получают 403 на чужие страницы (analytics для client/category-manager, one-c, admin, чужие workspace) — как раньше.
- Скриншоты просмотрены глазами: dashboard, analytics (1440/375), admin, users (1440/375/модалка), edit, one-c, кабинеты client/FA.

## Проблемы и заметки
- `resources/views/admin/users.blade.php` + `UserRoleController` — мёртвый код (маршрута нет, роут `admin.users.role.update` отсутствует); не трогал.
- `resources/views/partials/recent-queries.blade.php` больше не подключается (заменён `x-page.query-list`); файл вне моей зоны, можно удалить.
- Примеры вопросов в кабинетах ведут на `/chat` без подстановки текста. Просьба Агенту C (необязательно): поддержать в чате `?prompt=...` и подставлять в поле ввода — тогда плитки станут «спросить в один клик».
- ClickHouse не запущен: страницы моей зоны от него не зависят.
- Источники в журнале запросов в QA-данных (`clickhouse`, `documents`) — выдуманы сидером для проверки внешнего вида; реальные значения: llm/cache/policy/clarification/error.

## Полный прогон
`php artisan test --compact`: 2279 passed, 8 skipped, 0 failed (baseline 2279 сохранён).
