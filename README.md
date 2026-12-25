# laravel-audit-trail

An audit log for Eloquent models with one trait: who changed what, when and from where. Every entry holds
the difference, and a record can be brought back to the state it had at any entry.

The point of this package is that the log can be believed:

- **A change and its entry are one transaction.** If the entry cannot be written, the change does not
  happen either.
- **Old values come from the database, not from the model.** A model in memory may have been loaded before
  a colleague saved. The row is read under a lock, so each entry starts where the previous one ended, also
  when several servers write at the same time.
- **Quiet saves are recorded too.** `saveQuietly()` mutes listeners, not the log.

Works with Laravel 11, 12 and 13 on PHP 8.2 or newer.

## Install

The package is not on Packagist, so tell Composer where it is:

```bash
composer config repositories.audit vcs https://github.com/kasidit-wansudon/laravel-audit-trail
composer require kasidit-wansudon/laravel-audit-trail:dev-main
php artisan migrate
```

`php artisan vendor:publish --tag=audit-config` copies the few settings to `config/audit.php`.

## Quick start

```php
use Audit\AuditLog;
use Audit\AuditService;

class Product extends Model
{
    use \Audit\Traits\Auditable;

    // Never written to the log. Encrypted and hashed casts are left out without being listed.
    protected array $auditExclude = ['api_key'];
}

$product->update(['price' => 999]);

$entry = AuditLog::forModel(Product::class, $product->id)->latest()->first();   // or $product->auditLogs()
$entry->event;    // "updated"
$entry->diff();   // ["price" => ["old" => 500, "new" => 999]]
$entry->user;     // the signed-in user

AuditService::rollback($entry->id);                 // back to the state right after this entry
AuditService::rollback($entry->id, before: true);   // back to the state right before it
```

A story with a wrong price import that is taken back runs without an application:

```bash
composer install
php examples/wrong_import.php
```

## Rollback

A rollback concerns the whole record, not one entry: everything that was changed later is taken back as
well. It is an ordinary save, so listeners run and it gets an entry of its own, tagged `rollback:<id>`.
Rolling back to the state before that entry undoes it.

Deleted records return with their old id, from the trash or from nothing. `RollbackFailed` is thrown, and
nothing is changed, when the state cannot be reached: the record did not exist yet, a unique value belongs
to somebody else by now, or the row was deleted behind the back of the model.

Columns that are excluded, dropped or computed by the database keep the value they have. A row that comes
back from nothing has its excluded columns empty; if one of them must not be null, the rollback fails.

## Tags and pauses

```php
AuditService::tagged('import-42', fn () => $importer->run());
AuditLog::tagged('import-42')->get();

AuditService::withoutAuditing(fn () => $seeder->run());   // leaves no trace
```

In a queue job nobody is signed in. Call `auth()->setUser($user)` there if the entries should have a name.

## HTTP API

| Method | Path | Gate |
|---|---|---|
| GET | `/api/audit-logs` | `viewAudits` |
| GET | `/api/audit-logs/{id}` | `viewAudits` |
| GET | `/api/audit-logs/model/{type}/{id}` | `viewAudits` |
| POST | `/api/audit-logs/{id}/rollback` | `rollbackAudits`, receives the entry |
| DELETE | `/api/audit-logs/purge` | `purgeAudits` |

A gate that you do not define refuses everybody:

```php
Gate::define('viewAudits', fn (User $user) => $user->is_admin);
Gate::define('rollbackAudits', fn (User $user, AuditLog $entry) => $entry->auditable_type === Product::class);
```

The routes use the middleware `['api', 'auth']`. With Sanctum change it to `['api', 'auth:sanctum']`.

The list takes `user_id`, `model`, `event`, `tag`, `from`, `to` and `per_page` (up to 100). `to=2026-04-11`
includes that day. Pages have a cursor, follow `links.next`. The type in the path is the class name with
its backslashes encoded (`App%5CModels%5CProduct`) or the morph alias.

Rollback takes `{"before": true}` and answers with the new entry (the latest one if the record was in that
state already), or with 409 and a reason. Purge needs `{"before": "2026-01-01"}` and answers with
`{"deleted": 1234}`. An entry:

```json
{
  "id": 42,
  "event": "updated",
  "user": { "id": 1, "name": "Admin" },
  "auditable_type": "App\\Models\\Product",
  "auditable_id": 5,
  "diff": {
    "price":     { "old": 500,   "new": 999  },
    "is_active": { "old": false, "new": true }
  },
  "tags": [],
  "url": "https://shop.example/products/5",
  "ip_address": "203.0.113.1",
  "user_agent": "Mozilla/5.0",
  "created_at": "2026-04-11T10:00:00Z"
}
```

The URL is stored without its query string, because tokens like to travel there.

## Purging

```php
Schedule::command('audit:purge')->daily();
```

This deletes what is older than `keep_days` (90). `--days=365` keeps more. Less than `keep_days` is refused
on every way in, so somebody with the purge gate cannot wipe what happened this morning.

## Limits

- Only changes that go through a model are seen. `Product::where(...)->update()`, `insert()`, `upsert()`,
  pivot tables without a model and cascades in the database are not.
- The price per save: a transaction, two reads by primary key and one insert.
- The log is written to the default connection. A model on another connection is recorded, but then a
  crash between the two commits can separate change and entry.
- Because of the transaction, an exception in a `created`, `updated` or `deleted` listener now undoes the save.
- `with('auditLogs')` works everywhere, but `has('auditLogs')` and `whereHas()` fail on PostgreSQL when the
  key of the model is a number, because the log stores keys as text.
- The model refuses to change entries, but whoever has the database password can. There is no signature
  or hash chain.
- `updated_at` is not recorded. A new primary key starts a new history. Composite keys are not supported.
- Rolling back `bytea` columns on PostgreSQL is not supported. Binary columns on SQLite and MySQL are.

## Tests

```bash
composer install
composer test
```

One test lets four PHP processes with stale models fight over a row and then checks that no entry
contradicts the one before it. One test needs a server with several
connections and is skipped on SQLite, the one for binary columns on PostgreSQL. Set
`TEST_DB=pgsql` or `TEST_DB=mysql` and Laravel's `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` and
`DB_PASSWORD` to use a server. **It drops all tables of that database.**

What was run:

| PHP | Laravel | Database |
|---|---|---|
| 8.2 | 11.0.3, 12.78 | SQLite, MySQL 8.4 |
| 8.3 | 11.0.3, 13.49 | SQLite, MySQL 8.4 |
| 8.4, 8.5 | the newest 11, 12 and 13 | SQLite, some also PostgreSQL 14 and MySQL 9.6 |

11.0.3 is the oldest release that the test tools accept.

To repeat a run with the oldest Laravel:

```bash
composer update --with laravel/framework:11.0.3 --with symfony/console:~7.3.0
composer test
```

The second limit is for Laravel itself: releases this old cannot run their commands with Symfony Console 7.4.

## License

[MIT](LICENSE)
