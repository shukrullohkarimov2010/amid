# CONTRACTS — схемы данных между модулями

Версия 1 (2026-12-13). Менять может только координатор; агент, которому контракт мешает, пишет в `BUGS.md` → «Предложения». Все изменения аддитивные: существующие ключи ответов инструментов и события потока не переименовываются и не удаляются, потребитель обязан игнорировать неизвестные ключи и события.

Источники: `audit/nlp.md` §12, `audit/data.md` §9. Владелец реализации указан у каждого контракта.

## C1. `AnswerStatus` — машинный статус ответа (владелец: №1; потребители: №2, №3, клиент)

`app/Enums/AnswerStatus.php`, строковый enum:

| Значение | Когда | Раньше |
|---|---|---|
| `ok` | ответ получен, данные есть | — |
| `ok_zero` | запрос выполнен, ответ — ноль/пусто **по существу** (нет продаж у товара в периоде) | сливалось с «нет данных» |
| `no_data` | в запрошенном срезе данных нет (период вне истории, нет такого магазина в периоде) | `source=clarification` |
| `insufficient_data` | данных не хватает для вычисления (нет базы сравнения, нет расходов для чистой прибыли) | — |
| `data_gap` | такого показателя/сущности в данных нет вообще | `DataGapAdvisor` |
| `forbidden` | нет доступа по роли/категориям/магазинам | `ROLE_REFUSAL`, `NO_CATEGORIES_REFUSAL` |
| `source_unavailable` | источник недоступен (сеть, лимит, таймаут) | `data_source_unavailable` |
| `technical_error` | внутренняя ошибка | `TOOL_ERROR_FAILED` |
| `needs_clarification` | вопрос допускает существенно разные трактовки | `bareRequestAnswer` |
| `out_of_scope` | политика, посторонняя тема, запись | `source=policy` |

**Правило:** `technical_error` и `source_unavailable` никогда не оформляются текстом «нет данных». Статус идёт в метаданные ответа (`metadata.status`) и в SSE-событие `status` (C6).

## C2. `AccessScope` — единая область доступа (владелец: №2; потребители: №1 (резолверы), №3 (эндпоинты))

`app/Services/Authorization/AccessScope.php`, неизменяемое значение:

```
AccessScope {
  categories: list<string>|null   // null = без ограничения по категориям
  stores:     list<string>|null   // имена магазинов витрины после раскрытия иерархии; null = все
  hash:       string              // стабильный хэш (входит в ключ любого кэша)
}
```

- Создаётся один раз на запрос: `AccessScope::forUser(User)` (категории — `CategoryScope::forUser`, магазины — из `user_store_scopes` через иерархию C8).
- Единственная точка применения — `QueryCompiler::compileWhere` (условие ставится в SQL, а не в коде отбора); `assertScoped` проверяет оба измерения. Таблица без столбца магазина: справочная сетевого уровня — разрешена, прочие — закрыты (fail-closed).
- **Обратная совместимость:** у пользователя нет строк в `user_store_scopes` ⇒ `stores = null` (как сейчас). Ограничение включается только явной записью.
- Все справочники/подсказки/кэши, показывающие названия категорий и магазинов, фильтруются по `AccessScope` (NLP-001, DATA-005). Любой новый кэш содержит `hash`.
- Экспорт/передача диалога сравнивает `AccessScope` целиком (DATA-006).
- Эндпоинты детализации (`product-stores`, `store-shortages`, `store-dead-stock`, `table page`) обязаны вызывать `$tool->authorized($user)` и работать под `AccessScope` запросившего (DATA-002).

Миграции (`user_store_scopes`: `user_id`, `scope_type` ∈ `network|region|city|group|store`, `scope_ref`) создаются как файлы; **к реальной БД не применяются без явного согласия пользователя**; тесты — SQLite в памяти.

## C3. `EmptyReason` и коды недоступности источника (владелец: №2; потребитель: №1 для статуса)

`app/Services/Analytics/EmptyReason.php`: `none`, `no_rows_in_period`, `entity_not_found`, `zero_value`, `history_too_short`, `schema_missing`, `forbidden_scope`, `not_defined` (показатель не определён в слое), `partial_data`.
`DataSourceUnavailableException` получает код причины: `schema_missing`, `limit_exceeded`, `memory`, `timeout`, `syntax`, `network`, `unknown`. Соответствие статусам C1: `schema_missing`/`not_defined` → `data_gap`/`insufficient_data`; `limit_exceeded`/`memory`/`timeout`/`network` → `source_unavailable`; `syntax`/`unknown` → `technical_error`. Исключение без записи в лог не гасится.

## C4. Метаданные происхождения результата инструмента — `provenance` (владелец: №2)

К результату **каждого** инструмента добавляется ключ `provenance` (существующие ключи не меняются):

```json
"provenance": {
  "schema": "tool.provenance/1",
  "query_ids": ["…"],
  "table": "sales",
  "metrics": [{"id":"revenue","unit":"money","additive":{"time":true,"store":true,"category":true}}],
  "period": {"start":"2026-11-01","end":"2026-11-30","days":30,"complete_through":"2026-12-09","is_partial":false,"tz":"Asia/Dushanbe"},
  "filters": [{"field":"warehouse","op":"in","values":["…"],"origin":"text|carried|resolved"}],
  "scope_hash": "…",
  "checks": [{"id":"partial_last_day","status":"pass|warn|fail","handled":"excluded|flagged|none","detail":"…"}],
  "status": "ok|ok_zero|no_data|insufficient_data|…",
  "empty_reason": "none"
}
```

Потребители: `NumericProvenanceChecker` (сверка числа с конкретным `(metrics.id, scope_hash, period)`), `VerifiedLine` («Как получено»), `WidgetBuilder` (аддитивность и единицы берутся отсюда, а не из имени показателя — DATA-016), `FollowUpResolver`.

## C5. Состояние диалога: `ParsedQuestion` и `frame` (владелец: №1; читают №2 (триггеры причин), №3 (перерисовка))

`app/Services/Agent/ParsedQuestion.php` (поля — `audit/nlp.md` §12.1: `language`, `intent`, `metrics[]`, `dimensions[]`, `filters[]` с `origin`, `exclusions[]`, `period`, `comparison`, `order`, `limit`, `view`, `references[]`, `needs`, `assumptions[]`, `ambiguities[]`, `status`).

Кадр сохраняется на каждое сообщение ассистента: `chat_messages.meta.frame = { parsed: ParsedQuestion, plan: QueryPlan, result_digest: {...} }`, где

```
result_digest {
  tool, metric_ids[], dimension, period,
  rows: [{key, label, values{metric_id: number}}],   // показанные строки по порядку, не более N (N из config)
  truncated: bool, total_rows: int
}
```

Ветка копирует кадр родительского сообщения. Операции-правки над кадром: `set_period`, `add_comparison_period`, `set_filter`, `drop_filter`, `set_limit`, `set_order`, `switch_metric`, `switch_dimension`, `set_view`, `exclude`, `drill(reference)`, `restore(previous_frame)`. Перерисовка (`set_view`) пересобирает таблицу/график из `result_digest` **без нового запроса к данным**, если все нужные значения в digest; иначе — повторный запрос с теми же правами.
Флаг: `config('chat.dialogue_state')`, по умолчанию выключен, включается после сравнения «до/после» на рабочем наборе.

## C6. События потока SSE (владелец: №3 документирует существующие, №1 эмитит новые)

Существующие: `token` и `replace` — не менять (парсер обязан понимать оба; встречается CRLF). Новые, аддитивные:

| Событие | Полезная нагрузка | Эмитит |
|---|---|---|
| `status` | `{status: AnswerStatus, code?: string}` | №1 |
| `insight` | `{schema:"insight.result/1", …}` (C7), приходит **после** основного ответа | №1 по результату №2 |
| `widgets` | как сейчас; новые типы — C9 | №3 |

Клиенты, не знающие новых событий, обязаны игнорировать их без ошибки.

## C7. `insight.result/1` — результат движка причин (владелец: №2; текст — №1; виджеты — №3)

Схема — `audit/data.md` §9.3 без изменений по составу, с добавлением:

- `findings[].class` ∈ `fact` | `hypothesis` | `unverifiable`; **`fact` допустим только если `reconciliation.ok = true` и ни одна проверка с `severity=blocks_conclusion` не в состоянии `fail`.**
- `findings[].how_computed`: `{period, filters, query_ids}` — для кнопки «Как посчитано».
- `recommendations[]` обязательные поля (валидатор `RecommendationValidator` в зоне №2 **отбрасывает** рекомендацию, у которой нет любого из них, и не показывает её): `action` (что и над каким объектом: магазин/товар/сотрудник/период), `finding_id`, `evidence` (числа), `effect` (`{formula, assumptions[], low, high}` либо `null` — тогда числа эффекта нет), `confidence`, `how_to_verify` (`{metric, within_days}`), `priority`.
- `coverage`: `{queries, time_ms, truncated, dimension_share}`.
- `status` ответа по C1; пустой разбор → `empty_reason` и текст «значимых причин в данных не найдено» + какие разрезы/данные проверить.

Бюджет по умолчанию (задаётся в `config/semantic-layer.php → insights.budget`): не более 12 запросов, 20 с суммарно, глубина спуска 3, в каждый уровень не более 5 групп, дающих вместе не менее 80 % вклада. Исчерпание бюджета → `coverage.truncated = true`, а не бесконечный цикл.

**Фактический состав (№2, пакет C, реализовано в `App\Services\Insights\InsightEngine`; поля только добавляются).** Вызов: `app(InsightEngine::class)->explain(['measure' => 'revenue'|'quantity'|'margin', 'period' => 'last_7_days' | 'period_start'/'period_end', 'baseline_start'/'baseline_end' (иначе предыдущий период), 'compare_to' => 'same_period_last_year', 'stores' => [точные названия из данных], 'categories' => [...]], ?User)`; права берутся из пользователя, сужение вопроса права не расширяет.

- Верхний уровень: `schema`, `status` (C1), `scope {access_hash, categories, stores}`, `period {start, end, days, label, complete_through, is_partial, shifted, partial_days_excluded, tz}`, `basis {type, start, end, days, label, normalized_by, coverage, available, alternatives[]}`, `metric {id, label, unit, additive}`, `totals {current, basis, delta, delta_percent, significant, t, df, critical_t, paired, days, same_sign_share, median_change_percent}`, `decomposition[] {factor: price|volume|mix|new_items|lost_items, effect, share_percent}` (только выручка; пусто, если сверка не сошлась), `reconciliation {sum_of_parts, total, diff, tolerance, ok, checks[] {cut: category_vs_store|price_volume_mix, sum_of_parts, total, diff, ok}}`, `contributions {store|category: {groups[10] {group, current, basis, delta, delta_percent, share_of_change_percent, t, flagged, status}, rest {groups, delta}, groups_total, tested, candidates_with_series, peers {median_change_percent, count}}}` (топ-10 + «остальные» одной строкой: сумма сходится с итогом), `findings[]`, `data_checks[]` (как `provenance.checks`, с `facts`), `coverage {queries, time_ms, truncated, dimension_share, not_checked[], budget {max_queries, max_seconds, max_depth, exhausted_by}, served_from_cache}`, `recommendations[]`, `recommendations_discarded` (число), `empty_reason`, `caveats[]` (оговорки по данным, не ставшие находками: себестоимость не везде, витрина отстаёт), `summary` (проверяемая формулировка; ответ пишет №1 поверх), `next_checks[]` (только если причин нет), `provenance` (C4 + `insight_empty_reason`, `queries[] {id, purpose, rows, ms, cached}`, `query_count`, `time_ms`, `truncated`, `scope_hash`, `reconciled`).
- `findings[]`: `{id, class, kind, statement, confidence, subject {role: store|category|network|day|factor|check, value}, direction, magnitude {current, basis, delta, delta_percent, share_of_change_percent}, significance {t, df, critical_t, peer_z}|null, evidence[] {query_id, table, filters, rows, value, label}, how_computed {period, basis, filters, query_ids}}`, у `group_change` ещё `drivers[]` (категории внутри магазина / магазины внутри категории, у каждого `items[]` до товаров), `rest`, `drivers_reconciled`. `kind` ∈ `group_change` | `systemic_change` (всегда `hypothesis`) | `total_change` | `concentrated_in_day` | `price_volume_mix` | `new_store` (открытие внутри окна — не причина) | `data_artifact` (непройденная блокирующая проверка данных: сначала данные, потом причина) | `root_cause` (причина вне данных, всегда `unverifiable`).
- Статусы: причина названа → `ok`; значимых причин нет → `ok_zero` (`empty_reason = no_significant_cause`); блокирующая проверка данных и причин нет → `data_gap`; нет базы / окно короче `min_days` / бюджет исчерпан до результата → `insufficient_data` (`no_basis_data` | `window_too_short` | `budget_exhausted`); нет продаж по отбору → `no_data`; витрина не ответила → `source_unavailable`.
- Значимость (`semantic-layer.php → insights.significance`): итог — парный t (дни периода к тем же дням недели базы) при `alpha_total`; группа называется только если t выше критического с поправкой на число групп с заметной долей базы (`eligible_base_share`, `alpha_group`), её изменение ≥ `min_share_of_basis` (своё для магазинов и категорий) итога базы, оно отличается от изменения остальных групп (модиф. z ≥ `peer_modified_z`) и это не открытый внутри окна магазин. Нет любого условия — группа в причины не идёт.
- Рекомендация без любого из семи полей, без числа в `evidence`, на `unverifiable`-находке или при заблокированном выводе не выдаётся совсем. При непройденной блокирующей проверке данных или несошедшейся сверке все находки — не выше `hypothesis` с оговоркой «Вывод не подтверждён данными…».

## C8. Семантический слой и иерархия (владелец: №2; читают №1 (синонимы/словарь), №3 (аддитивность, подписи))

`config/semantic-layer.php`, сервис `App\Services\Analytics\SemanticLayer`: показатели (формула, таблица, единица, `additive` по измерениям, `status` `defined|partial|absent`, `components`, `synonyms` по языкам `ru|tg|en`, `caveats`, `answer_policy` для `absent`), разложения (`decompositions`), реестр проверок данных (`checks`), пороги (`thresholds`), иерархия магазинов (`dimensions.store`), бюджет движка (`insights.budget`), компания (`timezone`, `currency`, `week_starts_on`).
Иерархия магазинов: автообнаружение из справочника `stores` витрины (город — из названия в скобках, если источник пуст), поверх — переопределения компании (`region`, `city`, `format`, `opened`, `is_dc`, алиасы). **Новый магазин или уровень не требует правки кода**: недостающие поля = «не заданы», анализ группирует по доступным признакам.
Показатель со статусом `absent` (чистая прибыль, расходы, план/факт при отсутствии данных) никогда не подменяется близким: ответ — по `answer_policy` (`insufficient_data`/`data_gap`).
Лексика ru/tg/en для понимания вопросов лежит в слое/`lang/`; код `QueryPlanner` читает словари, а не зашивает слова (кроме уже существующих — переносятся поэтапно, без изменения поведения).

## C9. Входы виджетов (владелец: №3)

Виджеты строятся только из `tool result rows + provenance` (C4) или из `insight.result/1` (C7), числа не берутся из текста модели. Новые типы: `waterfall` (мост вкладов: `decomposition[]` + `reconciliation`), `finding_card`, `recommendation_card`, `kpi_delta` (с базой сравнения и пометкой неполного периода). Для любого числа элементов: топ-N + «остальные», поиск/сортировка внутри виджета, постраничность/виртуализация, агрегирование на верхнем уровне иерархии с раскрытием.

## C10. Результат оценки `eval:run --json` (владелец: №3)

`{schema:"eval.report/1", code_fingerprint, set: working|holdout, level: plan|full, scenarios: n, by_class: {class: {n, understood, source_ok, number_exact, no_false_empty, rights_ok, widget_matches, context_ok, hallucinated_numbers, p50_ms, p95_ms}}, llm_calls, failures_private_path}`. Для holdout `failures` на уровне вопросов не публикуются.
