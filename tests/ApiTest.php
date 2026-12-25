<?php

use Audit\AuditLog;
use Audit\AuditService;
use Audit\Tests\Admin;
use Audit\Tests\Product;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;

beforeEach(function () {
    $this->ada = AuditService::withoutAuditing(fn () => Admin::create(['name' => 'Ada', 'password' => 'x']));
});

afterEach(fn () => Relation::morphMap([], false));

function allow(string ...$gates): void
{
    foreach ($gates as $gate) {
        Gate::define($gate, fn () => true);
    }
}

it('is closed to guests and to users without the gate', function (string $method, string $path, string $gate) {
    $entry = lastEntry(Product::create(['price' => 1]));
    $path = 'api/audit-logs'.str_replace('{id}', $entry->id, $path);
    $others = array_diff(['viewAudits', 'rollbackAudits', 'purgeAudits'], [$gate]);

    $this->json($method, $path)->assertUnauthorized();
    allow(...$others);
    $this->actingAs($this->ada)->json($method, $path, ['before' => '2020-01-01'])->assertForbidden();
})->with([
    ['GET', '', 'viewAudits'],
    ['GET', '/{id}', 'viewAudits'],
    ['GET', '/model/'.rawurlencode(Product::class).'/1', 'viewAudits'],
    ['POST', '/{id}/rollback', 'rollbackAudits'],
    ['DELETE', '/purge', 'purgeAudits'],
]);

it('shows an entry the way the README does', function () {
    allow('viewAudits');
    $this->travelTo('2026-04-11 10:00:00');
    $product = Product::create(['price' => 500, 'is_active' => false]);
    $this->actingAs($this->ada);
    $product->update(['price' => 999, 'is_active' => true]);

    $this->getJson('api/audit-logs/'.lastEntry($product)->id)->assertOk()->assertExactJson([
        'id' => lastEntry($product)->id,
        'event' => 'updated',
        'user' => ['id' => $this->ada->id, 'name' => 'Ada'],
        'auditable_type' => Product::class,
        'auditable_id' => $product->id,
        'diff' => ['price' => ['old' => 500, 'new' => 999], 'is_active' => ['old' => false, 'new' => true]],
        'tags' => [],
        'url' => null,
        'ip_address' => null,
        'user_agent' => null,
        'created_at' => '2026-04-11T10:00:00Z',
    ]);
});

it('filters', function () {
    allow('viewAudits');
    $product = Product::create(['price' => 1]);
    $this->actingAs($this->ada);
    AuditService::tagged('sale', fn () => $product->update(['price' => 2]));
    $this->ada->update(['name' => 'Ada L.']);

    $ids = fn (array $query) => $this->getJson('api/audit-logs?'.http_build_query($query))->assertOk()->json('data.*.id');
    $all = AuditLog::orderByDesc('id')->pluck('id')->all();

    expect($ids([]))->toBe($all)
        ->and($ids(['user_id' => $this->ada->id]))->toBe([$all[0], $all[1]])
        ->and($ids(['model' => Product::class]))->toBe([$all[1], $all[2]])
        ->and($ids(['model' => Product::class, 'event' => 'updated']))->toBe([$all[1]])
        ->and($ids(['tag' => 'sale']))->toBe([$all[1]]);

    $this->getJson('api/audit-logs?event=exploded')->assertUnprocessable();
    $this->getJson('api/audit-logs?per_page=5000')->assertUnprocessable();
});

it('includes the whole last day and understands other time zones', function () {
    allow('viewAudits');
    config(['app.timezone' => 'Asia/Bangkok']);
    date_default_timezone_set('Asia/Bangkok');
    $this->actingAs($this->ada)->travelTo('2026-04-11 23:59:59');
    Product::create(['price' => 1]);

    $count = fn (string $query) => count($this->getJson("api/audit-logs?$query")->assertOk()->json('data'));

    expect($count('from=2026-04-11&to=2026-04-11'))->toBe(1)
        ->and($count('to=2026-04-10'))->toBe(0)
        ->and($count('from=2026-04-12'))->toBe(0)
        ->and($count('from=2026-04-11T16:59:59Z&to=2026-04-11T17:00:00Z'))->toBe(1)
        ->and($count('from=2026-04-11T17:00:00Z'))->toBe(0);

    date_default_timezone_set('UTC');
});

it('does not repeat entries on the next page when new ones arrive', function () {
    allow('viewAudits');
    $this->actingAs($this->ada);
    $product = Product::create(['price' => 0]);
    foreach (range(1, 4) as $price) {
        $product->update(['price' => $price]);
    }
    $expected = AuditLog::orderByDesc('id')->pluck('id')->all();

    $first = $this->getJson('api/audit-logs?per_page=3&event=updated')->assertOk();
    $product->update(['price' => 9]);
    $second = $this->getJson($first->json('links.next'))->assertOk();

    expect([...$first->json('data.*.id'), ...$second->json('data.*.id')])->toBe(array_slice($expected, 0, 4));
});

it('lists one record, by class name or by morph alias', function () {
    allow('viewAudits');
    $this->actingAs($this->ada);
    Relation::morphMap(['product' => Product::class]);
    $product = Product::create(['price' => 1]);
    Product::create(['price' => 2]);

    foreach (['product', rawurlencode(Product::class)] as $type) {
        $this->getJson("api/audit-logs/model/$type/{$product->id}")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.auditable_type', 'product');
    }
    expect(AuditLog::forModel(Product::class, $product->id)->count())->toBe(1)
        ->and(AuditService::rollback(lastEntry($product)->id)->is($product))->toBeTrue();
});

it('knows no entry with a number that is too long', function () {
    allow('viewAudits', 'rollbackAudits');
    $this->actingAs($this->ada);

    $this->getJson('api/audit-logs/'.str_repeat('9', 25))->assertNotFound();
    $this->postJson('api/audit-logs/'.str_repeat('9', 25).'/rollback')->assertNotFound();
});

it('rolls back over http and names who did it', function () {
    Gate::define('rollbackAudits', fn (Admin $admin, AuditLog $entry) => $entry->auditable_type === Product::class);
    $product = Product::create(['price' => 1]);
    $product->update(['price' => 2]);
    [$created, $updated] = history($product);
    $this->actingAs($this->ada);

    $this->postJson("api/audit-logs/{$updated->id}/rollback", ['before' => true])->assertOk()
        ->assertJsonPath('user.name', 'Ada')
        ->assertJsonPath('diff.price', ['old' => 2, 'new' => 1])
        ->assertJsonPath('tags', ["rollback:{$updated->id}"]);
    $this->postJson("api/audit-logs/{$created->id}/rollback", ['before' => true])->assertConflict();

    $this->ada->update(['name' => 'Eve']);
    $this->postJson('api/audit-logs/'.lastEntry($this->ada)->id.'/rollback')->assertForbidden();
    expect($product->fresh()->price)->toBe(1);
});
