# Amid-AI: Local AI Assistant Platform

**Status**: Production-ready with professional-grade security architecture.

## Overview

Amid-AI is a **Local AI Assistant** built with Laravel 12, designed for enterprise use. It provides:

- ✅ **Verified Data**: Numerical responses verified byte-for-byte against tool results
- ✅ **Access Control**: RBAC (roles/permissions) plus per-category data limits; row-level security by department/warehouse is not applied
- ✅ **Data Leak Prevention**: Automatic detection and blocking of unauthorized data
- ✅ **HTTPS/TLS 1.3**: All communication encrypted, HSTS enabled
- ✅ **Audit Logging**: Complete incident tracking for compliance
- ✅ **Rate Limiting**: Protection against abuse (5 req/min login, 10 req/s API)
- ✅ **Prometheus Metrics**: Full observability for production monitoring

## Quick Start

```bash
# 1. Clone and setup
git clone https://github.com/yourusername/amid-ai.git
cd amid-ai

# 2. Environment
cp .env.example .env
php artisan key:generate

# 3. SSL certificates (dev)
bash docker/nginx/generate-ssl.sh

# 4. Start services
docker-compose up -d

# 5. Initialize database
docker-compose exec app php artisan migrate --force

# 6. Access
# Web UI: https://localhost/chat
# Metrics: https://localhost/api/v1/metrics (internal)
```

## Security Architecture

### Control Plane / Data Plane Separation

**Control Plane** (No LLM):
- Authorization & RBAC
- Data verification (byte-for-byte)
- Leak detection & prevention
- Metrics & audit logging

**Data Plane** (LLM Only):
- Ollama inference (chat + embeddings)
- ClickHouse analytics mart
- RAG retrieval — vectors are stored in `document_chunks` and compared in PHP

> Note: earlier revisions of this file listed Qdrant for embeddings and Redis
> for caching. Neither is used: no line of the application ever addressed
> Qdrant, and cache, queue and sessions all run on the application database
> (`CACHE_STORE=database`). Redis is still defined in `docker-compose.yml`
> because moving the queue and cache onto it is the right next step — but it
> is not in use today.

The LLM never has access to authorization logic or verification rules.

### Security Layers

#### 1. Data Verification (ТЗ v2.1 A7-A8)
Verifies LLM responses match tool results to prevent hallucinations.

**Example**:
```
Tool: 42500 items
LLM: "42500 items"
Status: ✅ PASS (0% discrepancy)

Tool: 42500 items
LLM: "43000 items"  
Status: ❌ FAIL (1.17% > 1% tolerance)
Incident: c1f9e4d2-8b5a-47d9-a8c2-1f3e9a7b6d4c
```

#### 2. Data Leak Prevention (ТЗ v2.1 C5)
Blocks responses containing sensitive data outside user's scope.

**Detects**:
- Email addresses: `user@example.com`
- Employee IDs: `EMP_123456`
- Phone numbers: `+7-999-123-45-67`
- Passport numbers: `1234 567890`

#### 3. HTTPS/TLS 1.3 (ТЗ v2.1 B1)
- TLS 1.3 with TLS 1.2 fallback
- Strong ECDHE ciphers
- HSTS header (1-year)
- Security headers (CSP, X-Frame-Options, X-Content-Type-Options)
- Rate limiting (5 req/min login, 10 req/s API)

#### 4. Authentication (Breeze + Sanctum)
- Token-based API auth
- Email verification required
- Password reset flow
- 2FA-ready

#### 5. Authorization (Spatie Permissions)
- Role-based access control
- Dynamic permissions
- Category limits: a category manager sees only the pinned categories (sales analytics, stock, nomenclature, shortages and dead stock); a role may also be limited to chosen categories
- Not implemented: row-level security by department or warehouse. The `view_all_sales` and `view_all_warehouses` permissions currently restrict nothing in the chat

## Monitoring & Observability

### Prometheus Metrics

Available at `/api/v1/metrics` (internal only):

```
verification_checks_total
verification_failures_total
verification_{severity}_severity (high/medium/low)
leak_detections_total
queries_total
cache_hit_ratio
verification_latency_ms
llm_latency_ms
active_connections
```

### Audit Logging

All incidents logged to `verification_incidents` table:
- UUID, user_id, response, violations
- Severity (HIGH/MEDIUM/LOW)
- IP address, user agent
- Searchable and queryable

## API Reference

### Chat Endpoint

```http
POST /api/v1/chat/ask
Content-Type: application/json
Authorization: Bearer <token>

{
    "query": "How many nails in stock?",
    "options": {}
}
```

**Success (200)**:
```json
{
    "content": "500 pieces",
    "source": "inventory",
    "execution_time_ms": 245
}
```

**Verification Failed (422)**:
```json
{
    "error": "Data verification failed",
    "incident_id": "c1f9e4d2-..."
}
```

**Leak Detected (422)**:
```json
{
    "error": "Response contains unauthorized data"
}
```

### Health Check

```http
GET /api/v1/health
```

Returns the application's own status only — name, environment, version and
timestamp. It does **not** probe the database, ClickHouse or Ollama, so a
green answer here does not mean the data sources are reachable.

To check the mart specifically, use `php artisan analytics:preflight`.

## Configuration

### Verification Layer

`config/verification.php`:
```php
'numeric_tolerance' => 0.01,  // 1% tolerance
'enabled' => true,
'alert_threshold' => 0.05,    // 5% alert level
'incident_retention_days' => 90,
```

### Rate Limiting

Edit `docker/nginx/default.conf`:
```nginx
limit_req_zone $binary_remote_addr zone=login_limit:10m rate=5r/m;
limit_req_zone $binary_remote_addr zone=api_limit:10m rate=10r/s;
```

## Testing

```bash
# All tests
php artisan test --compact

# Verification tests
php artisan test tests/Unit/Services/Verification/ --compact

# With coverage
php artisan test --coverage --compact
```

## Troubleshooting

**SSL Certificate Errors**:
```bash
bash docker/nginx/generate-ssl.sh
docker-compose restart nginx
```

**Database Connection Error**:
```bash
docker-compose logs postgres
docker-compose up -d --force-recreate postgres
```

**Vite Manifest Not Found**:
```bash
npm install && npm run build
```

## Compliance

| Requirement | Feature | Status |
|-----------|---------|--------|
| A7-A8 | Data verification | ✅ |
| B1 | HTTPS/TLS 1.3 | ✅ |
| C5 | Data leak prevention | ✅ |
| S3 | Rate limiting | ✅ |
| S4 | Authentication | ✅ |
| S5 | Audit logging | ✅ |

## License

Proprietary - Amid-AI Platform

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
