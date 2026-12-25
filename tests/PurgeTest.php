<?php

use Audit\AuditLog;
use Audit\AuditService;
use Audit\Tests\Admin;
use Audit\Tests\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

beforeEach(function () {
    $this->travelTo('2026-06-30 12:00:00');
    config(['audit.keep_days' => 30]);
});

function entryOf(string $date): int
{
    return DB::table('audit_logs')->insertGetId([
        'event' => 'created', 'auditable_type' => Product::class, 'auditable_id' => '1', 'created_at' => $date,
    ]);
}

it('deletes what is older and keeps the rest', function () {
    entryOf('2026-01-01 00:00:00');
    entryOf('2026-05-31 11:59:59');
    $kept = entryOf('2026-05-31 12:00:00');

    $this->artisan('audit:purge')->expectsOutput('2 entries deleted.')->assertSuccessful();

    expect(AuditLog::pluck('id')->all())->toBe([$kept]);
});

it('works in batches', function () {
    DB::table('audit_logs')->insert(array_fill(0, 2500, [
        'event' => 'created', 'auditable_type' => Product::class, 'auditable_id' => '1', 'created_at' => '2026-01-01',
    ]));

    expect(AuditService::purge(now()->subDays(30)))->toBe(2500)->and(AuditLog::count())->toBe(0);
});

it('never tears a hole into the history when a clock was wrong', function () {
    entryOf('2026-01-01 00:00:00');
    $kept = [entryOf('2026-06-15 00:00:00'), entryOf('2026-01-02 00:00:00'), entryOf('2026-06-16 00:00:00')];

    AuditService::purge(now()->subDays(30));

    expect(AuditLog::oldest()->pluck('id')->all())->toBe($kept);
});

it('refuses to delete young entries', function () {
    entryOf('2026-06-29 00:00:00');
    Gate::define('purgeAudits', fn () => true);

    $this->artisan('audit:purge --days=1')->assertFailed();
    $this->artisan('audit:purge --days=soon')->assertFailed();
    $this->actingAs(new Admin(['name' => 'Ada']))
        ->deleteJson('api/audit-logs/purge', ['before' => '2026-06-30'])->assertUnprocessable();
    $this->deleteJson('api/audit-logs/purge')->assertUnprocessable();
    expect(AuditLog::count())->toBe(1);

    $this->deleteJson('api/audit-logs/purge', ['before' => '2026-05-01'])->assertOk()->assertExactJson(['deleted' => 0]);
});
