# laravel-audit-trail

Complete audit log for Laravel. Automatically records who changed what, when, from where, with full JSON diff and rollback support.

[![Laravel](https://img.shields.io/badge/Laravel-11-red)](https://laravel.com)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)

## Features

- One-line setup: add `Auditable` trait to any model
- Records: created, updated, deleted, restored
- Full JSON diff (old values vs new values)
- Captures: user ID, IP address, user agent, URL
- Rollback: restore model to any previous state
- Query API with filters
- Bulk exclude sensitive fields

## Quick Start

```php
// Add to any model
class Product extends Model {
    use \Audit\Traits\Auditable;

    // Optional: exclude sensitive fields
    protected array $auditExclude = ['password', 'api_key'];
}

// Automatically tracked — no code changes needed!
$product->update(['price' => 999]); // logged!

// Query audit logs
$logs = AuditLog::forModel(Product::class, $productId)->latest()->get();

// Rollback to previous state
AuditService::rollback($auditLogId);
```

## Database Schema

```sql
CREATE TABLE audit_logs (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id         INT UNSIGNED,
    user_type       VARCHAR(100),
    event           ENUM('created','updated','deleted','restored','custom') NOT NULL,
    auditable_type  VARCHAR(100) NOT NULL,
    auditable_id    BIGINT UNSIGNED NOT NULL,
    old_values      JSON,
    new_values      JSON,
    url             VARCHAR(1000),
    ip_address      VARCHAR(45),
    user_agent      VARCHAR(500),
    tags            JSON,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_auditable (auditable_type, auditable_id),
    INDEX idx_user (user_id),
    INDEX idx_created_at (created_at)
) ENGINE=InnoDB;
```

## API Reference

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/api/audit-logs` | List audit logs |
| GET | `/api/audit-logs/{id}` | Get log detail with diff |
| GET | `/api/audit-logs/model/{type}/{id}` | Logs for specific model |
| POST | `/api/audit-logs/{id}/rollback` | Rollback model to this state |
| DELETE | `/api/audit-logs/purge` | Purge old logs (admin) |

### Query Parameters

```
GET /api/audit-logs?
  user_id=1
  &model=App\Models\Product
  &event=updated
  &from=2026-01-01
  &to=2026-04-11
  &per_page=50
```

### Response Example

```json
{
  "id": 42,
  "event": "updated",
  "user": { "id": 1, "name": "Admin" },
  "auditable_type": "App\\Models\\Product",
  "auditable_id": 5,
  "diff": {
    "price":       { "old": 500,    "new": 999    },
    "is_active":   { "old": false,  "new": true   }
  },
  "ip_address": "203.0.113.1",
  "created_at": "2026-04-11T10:00:00Z"
}
```

## Related Projects

- [laravel-wms-core](https://github.com/kasidit-wansudon/laravel-wms-core)
- [laravel-permission-rbac](https://github.com/kasidit-wansudon/laravel-permission-rbac)

## License

MIT
