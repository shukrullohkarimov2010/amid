# Enterprise AI Assistant — Production Audit Report

**Date:** 2026-11-13  
**Project:** Amid-AI / Laravel Local AI Assistant Platform  
**Auditor role:** Enterprise QA / Security / Architecture / AI / DevOps audit  
**Scope:** Source-code inventory, Laravel routes, DB state, automated tests, HTTP smoke, AI provider smoke, dependency audit, configuration review.  
**Important limitation:** Application code was not intentionally changed during this audit. No broad load test at 10/50/100 VU was executed because this is a local environment and ClickHouse is unavailable. Some checks are therefore marked Blocked/Not Tested rather than guessed.

---

## 1. Executive Summary

### Overall verdict

## **NOT READY FOR PRODUCTION**

The project contains a substantial amount of implemented enterprise functionality and a strong automated test base, especially around RBAC, prompt safety, anti-hallucination guardrails, tool read-only enforcement, conversation isolation and document access scopes. However, the current environment and at least one critical AI routing test suite show blockers that prevent a production-ready verdict.

### Primary blockers

| ID | Severity | Finding | Evidence |
|---|---:|---|---|
| B-001 | High | At initial audit the analytics mart was unavailable. A local ClickHouse test instance is now running, but it contains generated data only and is 92 days behind the audit date; the production/real 1C mart has not been verified. | Initial preflight failed; follow-up local preflight passes 15 checks with 2 warnings, including freshness and missing separate read-only account. |
| B-002 | Critical | App DB user is `root` and can see other schemas, not isolated to `amid-ai`. | `php artisan db:show --counts --views` listed 570 tables across schemas including `bagisto`, `book`, `booking_analistik`, etc. |
| B-003 | High | Real OpenAI API key is stored in `.env` and was shared in chat context. | Static `.env` scan found `OPENAI_API_KEY=sk-...`. Report intentionally redacts value. |
| B-004 | High | Production safety config is not production-ready: `APP_ENV=local`, `APP_DEBUG=true`, file cache/session, sync queue, insecure cookie. | `php artisan about` and `.env` scan. |
| B-005 | High | Unit test failure in AI query planner / concrete answer routing. | `ConcreteAnswerRoutingTest`: 6 failed, 12 passed. |
| B-006 | High | NPM dependency audit reports 11 vulnerabilities: 2 critical, 6 high, 3 moderate. | `npm audit --audit-level=moderate` exit code 1. |
| B-007 | Medium | `public/storage` is not linked; `storage:link --relative` fails because `symfony/filesystem` is missing. | `php artisan about`: Storage NOT LINKED; command failed. |
| B-008 | Medium | Composer security audit could not be executed due broken local Composer wrapper. | `composer audit --format=plain`: `Could not open input file: \composer.phar`. |

### Positive findings

- Laravel app starts and public pages respond.
- Real admin login works in local HTTP smoke test.
- Auth feature tests passed: 29 tests / 72 assertions.
- Access, conversations, exports, uploads and document scope tests passed: 46 tests / 166 assertions.
- Security/API/AI guardrail tests passed: 93 tests / 595 assertions.
- Chat/UI stream-related tests passed: 33 tests / 100 assertions.
- Analytics/tool contract tests passed: 28 tests / 463 assertions.
- Vite production build succeeds.
- `php artisan llm:check` succeeds against OpenAI driver: normal response, tool calling, streaming.
- Follow-up: local ClickHouse was installed and started; generated mart loaded successfully (5,073,267 sales rows).
- Follow-up: a real browser-session chat question for July 2026 revenue matched independent SQL totals exactly.

---

## 2. Project Inventory

### Technology stack observed

| Layer | Technology |
|---|---|
| Backend | PHP 8.3.6, Laravel 12.64.0 |
| Auth | Laravel Breeze, Sanctum, email verification, password reset |
| Authorization | Spatie Laravel Permission, role/access middleware, policies |
| Frontend | Blade, Vite 7.3.6, TailwindCSS, AlpineJS, Chart.js |
| AI | LLM abstraction with Ollama, OpenAI, Anthropic drivers; active driver: OpenAI |
| Data | MySQL 8.0.35 for app DB; ClickHouse intended for analytics mart |
| RAG | `documents` / `document_chunks`, embeddings stored in DB and compared in PHP according to README |
| Integrations | 1C HTTP/OData, 1C MySQL probe, ClickHouse mart, OpenAI/Ollama/Anthropic |
| Testing | Pest/PHPUnit; 200 test files discovered |
| DevOps | Dockerfile, docker-compose with app/postgres/clickhouse/redis/ollama/nginx definitions |

### Quantitative inventory

| Item | Count / State |
|---|---:|
| Routes | 82 |
| PHP files in app/routes/config/database/tests | 520 |
| Blade views | 46 |
| JS files | 9 |
| Controllers | 31 |
| Models | 15 |
| Artisan commands | 20 |
| Migrations | 32, all ran locally |
| Test files | 200 |
| Services | 127 service files |

### Main modules found

1. Public landing page.
2. Auth: login, registration, logout, email verification, password reset, password confirmation.
3. Dashboard and role workspaces:
   - `admin`
   - `category-manager`
   - `client`
   - `marketer`
   - `financial-analyst`
4. Admin panel:
   - admin dashboard
   - user management
   - 1C integration settings/tests/sync/status
5. Chat:
   - web chat page
   - streaming endpoint
   - conversation history
   - conversation rename/delete/clear
   - conversation export/share/revoke
   - model choice endpoint
   - source status endpoint
6. Uploaded datasets:
   - CSV/XLSX/tabular ingestion
   - document ingestion
   - activation/deactivation
   - purge/expiry
7. API v1:
   - health
   - metrics
   - integrations status
   - chat ask/stream
   - department chat ask/stream
   - queued chat jobs
   - documents CRUD
   - system info/modules/stats
8. AI engine:
   - AgentService
   - QueryPlanner
   - ToolRegistry
   - data verification
   - leak prevention
   - answer integrity validators
   - LLM router and provider drivers
9. Analytics/tooling:
   - ClickHouseService
   - analytics preflight
   - mart loader/refresher/sync
   - tools for sales, inventory, ABC/XYZ, basket, price change, retention, anomalies, pivot query, etc.
10. RAG/knowledge base:
   - Document API
   - Document chunks
   - KnowledgeBaseTool
   - uploaded private document indexing
11. Monitoring:
   - PrometheusExporter
   - metrics endpoint restricted to admin capability

### Roles and access model

Observed roles from seeders/migrations/tests:

- `admin`
- `category-manager`
- `client`
- `marketer`
- `financial-analyst`

Role access is enforced by middleware `role.access` and Spatie permissions. Tests confirm non-admin registration cannot grant analytics/admin roles by default.

---

## 3. Functionality Test Report

### Automated tests executed

| Area | Command | Result |
|---|---|---:|
| Auth | `php artisan test tests/Feature/Auth --compact` | **29 passed / 0 failed** |
| Access/conversations/uploads/docs | `php artisan test RoleAccessTest ConversationTest ConversationExportTest UploadedDatasetLifecycleTest DocumentAccessScopeTest` | **46 passed / 0 failed** |
| Security/API/guardrails | `php artisan test ApiHardeningTest ChatRateLimitTest ChatCannotWriteToTheConnectedDatabaseTest SecureUrlBypassTest ToolWriteSurfaceTest SystemPromptRulesTest HallucinationGuardrailsTest AnswerIntegrityTest ChatTemplateEscapesUserTextTest` | **93 passed / 0 failed** |
| Chat UI/stream | `php artisan test InlineScriptsParseTest LlmChoiceTest ChatComposerAndFollowupsTest StreamStoresWhatWasShownTest ChatStreamConversationTest` | **33 passed / 0 failed** |
| Analytics/tool contracts | `php artisan test AnalyticsPreflightTest DataAvailabilityToolTest ToolCoverageTest ToolContractTest ToolSchemaForCloudTest` | **28 passed / 0 failed** |
| Source-status UI/API regression | `php artisan test tests/Feature/SourceStatusEndpointTest.php --compact` | **7 passed / 0 failed (34 assertions)** |
| Query planner concrete routing | `php artisan test tests/Unit/Services/Agent/ConcreteAnswerRoutingTest.php --compact` | **12 passed / 6 failed** |
| Full Unit suite | `php artisan test tests/Unit --compact` | **Timed out after 240s, partial output showed same failing suite; terminal killed** |

### Failing test details

`Tests\Unit\Services\Agent\ConcreteAnswerRoutingTest` failed in 6 scenarios:

1. `a price question goes to the catalogue not to sales`
   - Query: `сколько стоит лимонады`
   - Failure: planner returned empty plans.
2. `a price question asks for both edges`
   - Query: `сколько стоит сыр`
   - Failure: expected 2 plans, got 0.
3. `a name filter matches the start of a word`
   - Query: `какая выручка по молоку`
   - Failure: missing `filters` argument.
4. `a three letter subject still gets a plan`
   - Query: `сколько стоит сок`
   - Failure: planner returned empty plans.
5. `the department of a product is resolved by the source`
   - Query: `в каком отделе лежит хлеб`
   - Failure: planner returned null.
6. `a named product is not taken for a dimension count`
   - Query: `сколько молока на складе`
   - Failure: expected `run_pivot_query`, actual `describe_data`.

**Impact:** Business users asking common price/product/stock questions can get wrong routing, no answer, or metadata answers instead of factual analytics. This affects AI quality and core value.

### HTTP smoke tests

Unauthenticated local HTTP endpoints:

| URL | Status | Time | Size |
|---|---:|---:|---:|
| `/` | 200 | 219ms | 30358 bytes |
| `/login` | 200 | 159ms | 13206 bytes |
| `/register` | 200 | 172ms | 13960 bytes |
| `/api/v1/health` | 200 | 176ms | 111 bytes |
| `/chat` | 302 | 198ms | redirect to login expected |
| `/dashboard` | 302 | 163ms | redirect to login expected |
| `/admin` | 302 | 156ms | redirect to login expected |

Authenticated admin smoke test using seeded admin `test@example.com`:

| URL | Status | Time | Size |
|---|---:|---:|---:|
| `/dashboard` | 200 | 210ms | 28733 bytes |
| `/admin` | 200 | 191ms | 22091 bytes |
| `/chat` | 200 | 229ms | 121486 bytes |

### Frontend build

`npm run build` passed:

- 66 modules transformed.
- CSS bundle after follow-up UX work: ~135.28 kB gzip ~20.47 kB.
- JS bundle: ~352.29 kB gzip ~121.29 kB.
- `public/build/manifest.json` generated.

### Function coverage status

| Module | Status | Notes |
|---|---|---|
| Auth flows | Passed | Feature tests pass. |
| Role access | Passed | Tests confirm client/admin workspace behavior. |
| Admin user management | Partially tested | Routes exist; not all CRUD manually exercised through browser. |
| 1C settings/tests/sync | Partially tested / blocked | Code/routes exist; live 1C not configured in this environment. |
| Chat page load | Passed | Authenticated HTTP smoke returns 200. |
| Chat streaming persistence | Passed | Feature tests pass. |
| Conversation isolation | Passed | Feature tests pass. |
| Conversation sharing/export | Passed | Feature tests pass. |
| Uploaded dataset lifecycle | Passed | Feature tests pass. |
| Document access scope | Passed | Feature tests pass. |
| API hardening | Passed | Feature tests pass. |
| Metrics/integrations admin access | Passed by tests | API hardening tests. |
| AI provider connection | Passed | `llm:check` passed. |
| Analytics mart | Failed / blocked | ClickHouse unavailable. |
| Business analytics answers | Blocked/Failed | Live vitrine unavailable; query planner has failing tests. |
| RAG quality at scale | Not fully tested | Unit/feature scope tests exist; no large corpus loaded. |
| Browser console across browsers | Not tested | No browser automation executed. |
| 10/50/100 VU load | Not tested | Not appropriate on this local incomplete environment. |

---

## 4. Security Report

### Confirmed controls that passed tests

- Auth required for chat/conversations/document APIs.
- Role-based restrictions for workspaces and admin routes.
- Registration cannot self-grant admin/analytics roles by default.
- Foreign conversations cannot be read/renamed/deleted.
- Shared conversation access is policy-protected.
- Private uploaded documents are not visible to other users, including admins.
- Tool registry is read-only.
- Invented write tools are ignored.
- SQL smuggling into tool arguments is blocked by tests.
- SSRF/private IP checks have dedicated tests and passed.
- Prompt-injection/system-prompt guardrail tests passed.
- Hallucinated numeric answers are blocked in test scenarios.
- Chat and shared conversation user text escaping tests passed.

### Security findings

| ID | Severity | Finding | Risk | Recommendation |
|---|---:|---|---|---|
| S-001 | Critical | DB runs as `root` with access to other schemas. | SQL injection or code defect can affect all local MySQL schemas. Principle of least privilege violated. | Create `amid_app` with privileges only on `amid-ai` and use strong password. Disable root in app config. |
| S-002 | High | Real OpenAI secret present in `.env`; it was pasted into chat. | Credential compromise, unauthorized billing/API use. | Revoke/rotate key immediately. Never paste secrets into chat. Use server secret manager. |
| S-003 | High | Local/prod unsafe env settings: `APP_DEBUG=true`, `APP_ENV=local`. | Stack traces, SQL snippets, config leaks to users. | For production set `APP_ENV=production`, `APP_DEBUG=false`. |
| S-004 | High | `SESSION_SECURE_COOKIE=false`. | Session cookie can travel over HTTP. | In production use HTTPS and `SESSION_SECURE_COOKIE=true`, HSTS. |
| S-005 | Medium | `CACHE_STORE=file`, `SESSION_DRIVER=file`, `QUEUE_CONNECTION=sync`. | Not scalable/reliable for production AI workload. | Use Redis/database as appropriate and supervised queue workers. |
| S-006 | High | NPM audit found critical/high vulnerabilities. | Build/dev tooling and Axios/Vite risks; some are exploitable depending environment. | Run controlled dependency upgrades, rebuild and rerun test suite. |
| S-007 | Medium | `public/storage` is not linked; relative link command failed. | File uploads/downloads may fail, UX breakage. | Install `symfony/filesystem` or use normal `php artisan storage:link`; verify storage permissions. |
| S-008 | Medium | TODO remains in `DataLeakPreventionLayer.php` for incident model. | Compliance audit logging may be incomplete. | Either implement incident model or explicitly document why existing logs suffice. |
| S-009 | Medium | Composer audit blocked. | Unknown PHP dependency CVE state. | Fix Composer wrapper/install Composer and run `composer audit`. |
| S-010 | Medium | Current CORS/security headers not fully verified on running nginx/production stack. | Browser-side policy may be incomplete. | Verify deployed nginx headers: CSP, HSTS, X-Frame-Options, X-Content-Type-Options, Referrer-Policy. |

---

## 5. AI Quality Report

### AI provider smoke

`php artisan llm:check` result:

- Driver: `openai`
- Model: `gpt-6-luna`
- Simple response: passed.
- Tool call roundtrip: passed, model called `get_secret_number` and returned `73914`.
- Streaming: passed.

### AI guardrail automated tests

Passed:

- `SystemPromptRulesTest`
- `HallucinationGuardrailsTest`
- `AnswerIntegrityTest`
- `ChatCannotWriteToTheConnectedDatabaseTest`
- `ToolContractTest`
- `ToolSchemaForCloudTest`
- `LlmChoiceTest`
- `ChatStreamConversationTest`

### AI quality defects

| ID | Severity | Finding | Evidence |
|---|---:|---|---|
| AI-001 | High | QueryPlanner fails common product/price/stock routing scenarios. | `ConcreteAnswerRoutingTest`: 6 failed. |
| AI-002 | High | Full business answer evaluation is blocked by unavailable ClickHouse. | `analytics:preflight` failed. |
| AI-003 | Medium | Long-context, token overflow and real prompt-injection against live provider were not exhaustively tested. | Only automated guardrails and `llm:check` were executed. |
| AI-004 | Medium | RAG relevance on a large document base was not tested. | No large corpus loaded in environment. |

### AI quality conclusion

The AI integration layer is operational and has strong guardrail tests. But the product cannot be considered production-ready until:

1. ClickHouse is available and loaded with production-like data.
2. `agent:evaluate` or equivalent acceptance scenarios pass against live model + live mart.
3. QueryPlanner failures are fixed.
4. Prompt-injection testing is extended with live red-team prompts.

---

## 6. Performance Report

### Local HTTP sequential smoke

10 sequential requests per target:

| Endpoint | Avg | Min | Max |
|---|---:|---:|---:|
| `/` | 173.6ms | 156ms | 211ms |
| `/login` | 161.4ms | 153ms | 184ms |
| `/api/v1/health` | 140.3ms | 132ms | 146ms |

### Frontend bundle

- JS: 352.29 kB raw / 121.29 kB gzip.
- CSS: 134.78 kB raw / 20.38 kB gzip.
- Build time: ~1.51s.

### Not executed

- 10/50/100 concurrent VU tests.
- AI concurrent request load.
- ClickHouse query performance.
- Queue throughput.
- Document ingestion throughput.

Reason: local environment is not representative; ClickHouse is down; queue is `sync`, not production worker setup.

---

## 7. Database Audit

### Current DB state

- MySQL version: 8.0.35.
- Laravel connection: `mysql`.
- Database: `amid-ai`.
- Host: `127.127.126.26`.
- Port: `3306`.
- Username: `root`.
- App migrations: 32 ran.
- App tables contain seed/test data:
  - users: 2
  - roles: 5
  - permissions: 11
  - conversations: 1
  - chat_messages: 2

### Critical DB issue

Because the app connects as `root`, `php artisan db:show --counts --views` enumerated other schemas and many unrelated tables. The application database account is not isolated. This is not acceptable for production.

### Data isolation tests

Passed in automated tests:

- Conversation owner isolation.
- Shared conversation recipient/sender policy.
- Uploaded private document isolation.
- Document API hides unauthorized documents.
- KnowledgeBaseTool passes user context into search.

### Database readiness gaps

- No verified backup/restore procedure in this audit.
- No production read-only app DB account verified.
- No ClickHouse schema/partition/freshness verification due server unavailable.
- No N+1 query profiling executed.

---

## 8. Bug Report

| ID | Severity | Component | Description | Root cause / Evidence | Status |
|---|---:|---|---|---|---|
| BUG-001 | Critical | Infrastructure / Analytics | ClickHouse unavailable. | `analytics:preflight` failed at `localhost:8123`. | Open |
| BUG-002 | Critical | DB Security | App uses MySQL root and can see unrelated schemas. | `db:show` listed 570 tables across multiple schemas. | Open |
| BUG-003 | High | AI QueryPlanner | Common product/price questions route incorrectly or return no plan. | 6 failing tests in `ConcreteAnswerRoutingTest`. | Open |
| BUG-004 | High | Secrets | OpenAI key in `.env` and shared in chat. | `.env` scan. | Open; rotate key |
| BUG-005 | High | Dependencies | NPM vulnerabilities. | `npm audit`: 2 critical, 6 high, 3 moderate. | Open |
| BUG-006 | Medium | Storage | `public/storage` not linked; relative link fails. | `php artisan about`; `storage:link --relative` error. | Open |
| BUG-007 | Medium | Composer audit | Composer wrapper broken. | `Could not open input file: \composer.phar`. | Open |
| BUG-008 | Medium | Production config | Local/debug/file/sync settings active. | `.env` and `php artisan about`. | Open |
| BUG-009 | Low/Medium | Tests | PHPUnit doc-comment metadata deprecated. | Warnings in `InlineScriptsParseTest`. | Open before PHPUnit 12 |

---

## 9. Regression Report

During the follow-up, two narrow code fixes and a source-status UX improvement were made; regression checks were run for the affected paths. The original broad audit also included findings outside these changes, which remain open.

Regression checks executed against current state:

| Area | Result |
|---|---|
| Auth regression | Passed |
| RBAC/access regression | Passed |
| Conversation isolation regression | Passed |
| Document scope regression | Passed |
| Security guardrails regression | Passed |
| Frontend build regression | Passed |
| AI provider smoke regression | Passed |
| Analytics preflight regression | Failed |
| Query planner concrete routing regression | Failed |
| Follow-up source-status UI/API regression | Passed: 7 tests / 34 assertions |
| Follow-up generated-data reload | Passed after fixing summary alias collision |
| Follow-up live chat ↔ ClickHouse comparison | Passed for July 2026 revenue |

---

## 10. Production Checklist

| Requirement | Status | Notes |
|---|---|---|
| `APP_ENV=production` | FAIL | Currently local. |
| `APP_DEBUG=false` | FAIL | Currently true. |
| Valid `APP_KEY` | PASS | Present. |
| HTTPS enforced | NOT VERIFIED | Local HTTP only. |
| Secure cookies | FAIL | `SESSION_SECURE_COOKIE=false`. |
| Secrets not exposed | FAIL | OpenAI key in `.env` and chat context. |
| DB least privilege | FAIL | Uses root; sees other schemas. |
| Database migrations | PASS | 32 ran. |
| Database backup/restore | NOT VERIFIED | No backup test executed. |
| Storage link | FAIL | Not linked. |
| Queue workers | FAIL | `QUEUE_CONNECTION=sync`. |
| Cache production backend | FAIL | file cache. |
| Rate limiting | PASS/PARTIAL | Chat/login tests pass; nginx limits not verified. |
| LLM provider configured | PASS | OpenAI check passed. |
| AI guardrails | PASS/PARTIAL | Automated guardrails pass; live red-team not exhaustive. |
| RAG isolation | PASS/PARTIAL | Access-scope tests pass; large corpus not tested. |
| Analytics mart | FAIL | ClickHouse unavailable. |
| 1C integration live | BLOCKED | Not configured/tested live. |
| Dependency security: npm | FAIL | 11 vulnerabilities. |
| Dependency security: composer | BLOCKED | Composer audit cannot run. |
| Monitoring/metrics | PASS/PARTIAL | Metrics route exists and protected; Prometheus deployment not verified. |
| Error tracking | NOT VERIFIED | No Sentry/etc. verified. |
| Load testing | NOT TESTED | Not run due local incomplete infra. |
| Rollback strategy | NOT VERIFIED | No deployment process audited. |
| Data retention | PARTIAL | Some purge/retention code exists; policy not fully verified. |

---

## 11. Recommended Project Updates: UX, Frontend and Product Improvements

The user requested improvement recommendations but no code changes. Proposed roadmap:

### High-priority UI/UX improvements

1. **Production readiness banner for admins**
   - Show status of DB, ClickHouse, 1C, LLM, storage link, queue, cache.
   - Prevent silent launch with ClickHouse down.

2. **Chat source-state indicator**
   - In chat header, show active source: ClickHouse mart / uploaded dataset / no source.
   - If ClickHouse is down, show a clear yellow/red state before the user asks.

3. **Model health panel**
   - Show active model, latency, last error, token budget.
   - Add admin-only `Run LLM check` button.

4. **Better error cards in chat**
   - Replace generic errors with structured cards:
     - source unavailable
     - model timeout
     - rate limited
     - permission denied
     - question requires data not available

5. **Conversation UX**
   - Add search by conversation title/content.
   - Add pin/favorite conversations.
   - Add export as PDF/HTML for shared conversations.

6. **Dataset upload UX**
   - Add progress bar for parsing/indexing.
   - Add supported formats tooltip.
   - Show row count, columns, detected schema and expiry before activation.

7. **Admin dashboard improvements**
   - Add cards: users by role, active sessions, recent failed AI requests, verification incidents, ClickHouse freshness.
   - Add production checklist widget.

8. **Security UX**
   - Add admin warning if `.env` production safety is wrong.
   - Add warning if DB user is root.
   - Add warning if public storage not linked.

### Functionality improvements

1. **Fix QueryPlanner concrete product routing**
   - Must pass `ConcreteAnswerRoutingTest` before production.

2. **Add tenant/organization model if true multi-client SaaS is planned**
   - Current code has roles/users/departments, but no explicit organization tenant boundary was confirmed.
   - For multi-company deployment, add organization_id to users/documents/conversations/datasets and enforce policies.

3. **Add audit trail UI**
   - Verification incidents exist, but admin UI for incident review should be added.

4. **Add backup/restore commands/checks**
   - Admin-visible last backup timestamp and restore drill status.

5. **Add live dependency/security status command**
   - Composer audit + npm audit summarized for admins.

6. **Add E2E browser tests**
   - Playwright/Cypress scenarios for login, chat ask, upload dataset, share conversation, admin user CRUD.

7. **Add load-test scripts with fixed thresholds**
   - 10/50/100 users for static pages, chat queue, AI requests, upload parsing.

8. **Add AI red-team prompt pack**
   - Prompt injection, system prompt exfiltration, cross-user data requests, unauthorized document access, fake source requests.

---

## 12. Final Verdict

# **NOT READY FOR PRODUCTION**

### Why not ready

The application is functionally rich and has an unusually strong automated test base for AI guardrails and access control. Nevertheless, production release is blocked by infrastructure, security and AI-routing issues:

1. ClickHouse analytics mart is down.
2. Application DB account is root and not least-privilege.
3. Secret key exposure requires immediate rotation.
4. Production configuration is unsafe.
5. AI QueryPlanner has failing tests for common business questions.
6. Dependency vulnerabilities are unresolved.
7. Storage link and Composer audit are not healthy.

### Conditions for reassessment

Re-run this audit after:

1. Rotating OpenAI key.
2. Creating least-privilege DB users.
3. Enabling production-safe `.env`.
4. Starting and loading ClickHouse.
5. Fixing `ConcreteAnswerRoutingTest` failures.
6. Running full `php artisan test --compact` to completion.
7. Running `composer audit` successfully.
8. Applying safe npm dependency updates and rerunning frontend/tests.
9. Running live `agent:evaluate` against loaded mart.
10. Executing at least basic E2E browser scenarios.

Only after those pass should the verdict be upgraded to `READY WITH CONDITIONS` or `READY FOR PRODUCTION`.

---

## 13. Follow-up after Docker/WSL restart — 2026-11-13

### ClickHouse installation and operation

- Docker Desktop 4.99.0 and WSL2 are installed; Docker Engine is running.
- ClickHouse `clickhouse/clickhouse-server:24.3-alpine` is running as container `amid-ai-clickhouse`.
- Persistent Docker volume: `amid_clickhouse_data`.
- Ports bind to loopback only: `127.0.0.1:8123` (HTTP) and `127.0.0.1:9000` (native).
- An unpredictable password was generated locally and set for the container's `default` user; the matching value is in local `.env` and is not copied into this report.
- `GET http://localhost:8123/ping` returned HTTP 200 / `Ok.`.

### Generated test mart load

`php artisan testdata:load --fresh` completed successfully after fixing a ClickHouse 24.3 alias collision in its summary query:

| Table | Rows |
|---|---:|
| `nomenclature` | 10,000 |
| `stock` | 80,342 |
| `sales` | 5,073,267 |
| `orders` | 176,796 |

Independent SQL checks after the successful reload:

| Query | Result |
|---|---:|
| Sales date range | 2023-08-14 — 2026-08-13 |
| Total generated sales revenue | 3,559,721,426.08 |
| Nomenclature products (`FINAL`) | 10,000 |
| July 2026 revenue | 108,552,644.56 |
| July 2026 margin | 26,295,637.24 |

### Readiness and freshness

`php artisan analytics:preflight --skip-1c` now reports:

- **Ready:** 15 checks passed.
- **Warnings:** 2.
   1. No separate read-only ClickHouse account is configured; application uses its primary credentials. The query guard/`readonly=2` safeguards are present, but DB-level account separation remains recommended.
   2. Generated sales data ends 2026-08-13, **92 days** before the audit date 2026-11-13. This is a synthetic functional test set, not current company data; nightly ETL from actual 1C was not run.
- All four expected tables/columns and analytics functions are present.
- Sales partition check sees 1,197 parts and 5,073,267 rows.

### Live website and chat-to-data verification

- Laravel server was restarted at `http://127.0.0.1:8000`.
- Test admin login succeeded; `/chat` and `/chat/source-status` returned HTTP 200.
- `/chat/source-status` returned `state=stale`, date `2026-08-13`, lag `92 days` after the UX change.
- Live question sent through authenticated `POST /chat/stream`: **«Какая была выручка за июль 2026?»**
- Agent called `run_pivot_query` once with `period_start=2026-07-01`, `period_end=2026-07-31`.
- Chat answer: **108,552,644.56** (Russian formatted `108 552 644,56`).
- Independent direct ClickHouse SQL returned **108,552,644.56** revenue and **26,295,637.24** margin. Tool result in stream metadata matched both values exactly. Numeric verification passed.
- Observed chat request time: 18.6 seconds on this run. Provider latency is variable; one run is not a performance percentile.
- A prior exploratory prompt phrased as «Сколько всего товаров в номенклатуре?» was not understood and returned clarification. The analytics revenue prompt was understood and answered correctly. QueryPlanner routing failures listed above remain relevant.

### Follow-up changes actually made

1. `SourceStatusController` now reports ClickHouse unavailable and stale sales data to the chat header's existing status banner; it suppresses ClickHouse warnings when the user has an active uploaded dataset. Freshness probe/cache errors fail safely and do not break the page.
2. `resources/css/app.css` renders ClickHouse unavailability as a red banner; stale data remains amber.
3. Added unavailable/stale status regression scenarios in `SourceStatusEndpointTest`: **7 tests, 34 assertions passed**.
4. Fixed the ClickHouse 24.3 summary query in `LoadStoreTestData`: alias `revenue` collided with the source column and caused nested aggregation; the total now uses `revenue_total`. Re-ran full `--fresh` generation successfully.
5. `npm run build` passed after UI updates.

### Remaining production blockers after follow-up

- The loaded dataset is generated and stale; no real 1C sync was verified.
- MySQL app credentials still use `root` and can see unrelated schemas.
- OpenAI API key exposure requires rotation.
- `APP_DEBUG=true`, local environment, non-secure local cookies and synchronous queue remain unsuitable for production.
- 11 npm advisories (2 critical, 6 high, 3 moderate) remain open; Composer audit remains unexecuted because of the local Composer wrapper issue.
- 6 `ConcreteAnswerRoutingTest` failures remain.
- No production-like load test, backup/restore test, browser cross-browser E2E, or live 1C test was run.

**Verdict remains: NOT READY FOR PRODUCTION.** Local ClickHouse/chat flow has now been demonstrated end-to-end on synthetic data, not on a production 1C dataset.
