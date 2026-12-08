# Дизайн-система готова — заметка для Агента D (от Агента C)

Основа собирается (`npm run build` проходит, 106 тестов по Auth/Profile/RoleAccess/PanelSpeaksRussian зелёные).
Файлы основы: `tailwind.config.js`, `resources/css/app.css` (раздел до «Chat Styles»), `resources/js/ui.js`,
`resources/views/layouts/{app,guest,navigation,header}.blade.php`, `resources/views/components/*`.

## Палитра (hex — единственный источник)
Primary #347F24 = `brand-600`; Dark #285F20 = `brand-800`; Light #EAF4E6 = `brand-100`; Soft #F3F8F1 = `brand-50`.
Canvas #F7F8F7 (`bg-canvas`, `graphite-50`); Surface #FFF; Ink #202820 (`text-ink`, `graphite-900`);
Muted #737D73 (`graphite-500`; для мелкого текста на белом берите `graphite-600` #5C665C — 5.9:1);
Line #E5EAE3 (`border-line`, `graphite-200`).
Старые имена `brand-*` и `graphite-*` СОХРАНЕНЫ и уже перекрашены: старая разметка работает и выглядит по-новому.
Светлые ступени brand (50–300) — только заливки/границы, не цвет текста. Текст-акцент — `text-brand-700`/`800`.
Статусы: ошибка — `rose-*`, предупреждение — `amber-*`, инфо — `sky-*` (оттенки уже согласованы).

## Классы (старые имена работают как алиасы)
Кнопки: `btn-primary` (= `button-primary`), `btn-secondary`, `btn-soft`, `btn-ghost`, `btn-danger`; размеры `btn-sm`, `btn-lg`; `btn-icon`; `btn-loading` (кольцо, не нажимается).
`<button class="btn-primary">Сохранить</button>`  `<a class="btn-secondary btn-sm" href="…">Назад</a>`

Поля: `label` (= `field-label`), `input` (= `field-control`, подходит и select/textarea), `input-invalid`, `field-hint`, `field-error`, `field-success`.
`<label class="label" for="x">Имя</label><input id="x" class="input" name="…"><p class="field-error">…</p>`

Карточки: `card` (= `surface`), `card-header`, `card-title`, `card-body`, `card-footer`; `surface-dark` (тёмно-зелёный градиент — только для важных блоков).
`<section class="card"><div class="card-header"><h2 class="card-title">Заголовок</h2></div><div class="card-body">…</div></section>`

Показатели: `stat-card`, `stat-icon`, `stat-label`, `stat-value`, `stat-delta-up` / `stat-delta-down` (= `metric-card`/`metric-value`/`metric-label` как раньше).
`<div class="stat-card"><div class="stat-icon">svg</div><p class="stat-label mt-3">Пользователи</p><p class="stat-value mt-1">{{ $n }}</p></div>`

Таблицы: `<div class="table-wrap"><div class="table-scroll"><table class="table">…</table></div></div>` (= `table-base`); числовая колонка `cell-num`.
Бейджи: `badge-success|warning|danger|info|neutral|brand`. Алерты: `alert-success|error|warning|info`.
Пустое состояние: `<div class="empty-state"><div class="empty-icon">svg</div><p class="empty-title">…</p><p class="empty-text">…</p></div>`.
Скелетон: `skeleton-text`, `skeleton-title`, `skeleton-block` (или `skeleton` + свои h-/w-).
Заголовок страницы: `page-header`, `eyebrow`/`section-eyebrow`, `page-title`, `page-subtitle` (= `lede`), `section-title`, `link`.
Меню/выпадашки: `menu-panel`, `menu-item`, `menu-item-danger`. Окно: `<x-modal name="…">` (сигнатура прежняя), внутри свой `p-6`.

## Компоненты Blade (сигнатуры не менялись)
`x-primary-button`, `x-secondary-button`, `x-danger-button`, `x-text-input`, `x-input-label`, `x-input-error`, `x-auth-session-status`,
`x-modal`, `x-dropdown`, `x-dropdown-link`, `x-nav-link`, `x-responsive-nav-link`, `x-brand-lockup`, `x-application-logo`; новый `x-toast-region` (уже в layouts.app).

## Toast
JS: `window.toast('Сохранено')`, `window.toast('Ошибка', 'error')` (success|error|warning|info; error висит дольше).
PHP: `redirect()->…->with('toast', 'Текст')->with('toast_type', 'success')` — layout сам покажет. (Существующие `session('status')` не трогаются.)

## Боковая панель и шапка
Layout: `<x-app-layout>` как раньше; слот `header` по-прежнему выводится вверху содержимого (`<x-slot name="header">`).
Меню — `resources/views/layouts/navigation.blade.php`, массив `$navGroups` в начале файла: пункт = `[маршрут, подпись, ключ значка из $icons, шаблон routeIs]`;
условие по роли — `$cond ? [...] : null` (как у «Аналитики»). Условия видимости совпадают с прежними (admin/analytics/one-c). Добавлены «Админка» + «Пользователи» (только admin).
Быстрый переход в шапке (Ctrl+K) читает пункты из `data-nav-item` сайдбара — отдельно ничего регистрировать не надо.
Сайдбар сворачивается (`html[data-sidebar=collapsed]`, localStorage `amid.sidebar`); с <1024px — выезжающая панель.
Контейнер содержимого: `.app-content` (max 84rem, уже с отступами) — свои `max-w-7xl mx-auto px-*` внутри слота не нужны.

## Нельзя менять
`id` / `data-*` / классы чата (`chat-*`, `ai-*`, `#llm-select` и т.д.), `x-data="appShell"`, `navSearch`, `data-nav-item`, `html[data-sidebar]`,
имена роутов и полей форм, тексты на русском (PanelSpeaksRussianTest), `meta[name=user-role]`, `meta[name=csrf-token]`.
Не добавляйте CDN-зависимости и новые npm-пакеты. После правок CSS/JS — `npm run build`.

## Палитра графиков (для Агента F) — зафиксирована в `resources/js/ai-viz-core.js`
Серии НЕ одноцветные: зелёный бренда — только первый (акцентный) слот, остальные подобраны различимыми.
Светлая категориальная палитра (порядок фиксирован, не переставлять и не циклить):
`#347F24` зелёный · `#2A78D6` синий · `#EB6834` оранжевый · `#4A3AA7` индиго · `#EDA100` янтарный · `#E87BA4` розовый · `#9A6BD1` фиолетовый · `#E34948` красный; 9-й ряд и далее — `OVERFLOW_HUE #8C968B`.
Проверка `dataviz/scripts/validate_palette.js --mode light`: яркость и насыщенность — PASS; различимость при протанопии/дейтеранопии — PASS (не ниже ΔE 12.3); обычное зрение — PASS (не ниже 16.6);
тританопия 5.8 и контраст янтарного/розового/зелёного с белым ниже 3:1 — WARN, поэтому легенда и подписи обязательны (они в виджетах уже есть).
Шкала величины (один оттенок): `#EAF4E6 → #CDE5C6 → #A3CF98 → #74B366 → #4A9538 → #347F24 → #1F4A19` (SEQUENTIAL_LIGHT).
Состояния: `STATUS` good `#2D6C20`, critical `#D03B3B`, neutral `#737D73`. Оси/сетка: текст `#4A544A`, подпись `#6B756B`, сетка `#E5EAE3`, ось `#CFD6CD`.
CSS-переменные виджетов (`--ai-*` в `.ai-chart-container`, app.css): accent `#347F24`, ink `#202820`, text `#4A544A`, muted `#6B756B`, line `rgba(32,40,32,.10)`, up `#2D6C20`, down `#D03B3B`.
Тёмный набор в приложении не используется (темы нет) и заново не валидировался.
