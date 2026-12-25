<?php

use Audit\AuditLog;
use Audit\AuditService;
use Audit\RollbackFailed;
use Audit\Tests\Product;
use Audit\Tests\Voucher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('returns to the state right after an entry, whatever changed since', function () {
    $product = Product::create(['price' => 1, 'stock' => 1]);
    $product->update(['price' => 2]);
    $target = lastEntry($product);
    $product->update(['stock' => 5]);
    $product->update(['price' => 3, 'options' => ['size' => 'L']]);
    $product->update(['price' => 4, 'is_active' => false]);

    $restored = AuditService::rollback($target->id);

    expect($restored->fresh()->only('price', 'stock', 'options', 'is_active'))
        ->toBe(['price' => 2, 'stock' => 1, 'options' => null, 'is_active' => true]);
});

it('returns to the state right before an entry', function () {
    $product = Product::create(['price' => 1, 'stock' => 1]);
    $product->update(['price' => 2]);
    $product->update(['stock' => 9]);

    AuditService::rollback(history($product)[1]->id, before: true);

    expect($product->fresh()->only('price', 'stock'))->toBe(['price' => 1, 'stock' => 1]);
});

it('is recorded itself, so it can be undone', function () {
    $product = Product::create(['price' => 1]);
    $product->update(['price' => 2]);

    AuditService::rollback(history($product)[0]->id);
    $undo = lastEntry($product);
    expect($undo->tags)->toBe(['rollback:'.history($product)[0]->id])
        ->and($undo->diff())->toBe(['price' => ['old' => 2, 'new' => 1]]);

    AuditService::rollback($undo->id, before: true);
    expect($product->fresh()->price)->toBe(2);
});

it('writes nothing when the record is in that state already', function () {
    $product = Product::create(['price' => 1]);

    AuditService::rollback(lastEntry($product)->id);

    expect(events($product))->toBe(['created']);
});

it('repairs a change that went around the model', function () {
    $product = Product::create(['price' => 1]);
    $product->update(['price' => 2]);
    DB::table('products')->update(['price' => 77]);

    AuditService::rollback(lastEntry($product)->id);

    expect($product->fresh()->price)->toBe(2)
        ->and(lastEntry($product)->diff())->toBe(['price' => ['old' => 77, 'new' => 2]]);
});

it('takes a record out of the trash, and puts it back there', function () {
    $product = Product::create(['price' => 1]);
    $product->delete();
    [$created, $deleted] = history($product);

    AuditService::rollback($created->id);
    expect(Product::find($product->id))->not->toBeNull()->and(lastEntry($product)->event)->toBe('restored');

    AuditService::rollback($deleted->id);
    expect(Product::find($product->id))->toBeNull()->and(lastEntry($product)->event)->toBe('deleted');
});

it('brings a deleted row back with its key, its dates and its bytes', function () {
    $this->travelTo('2026-01-01 08:00:00');
    $picture = "\x89PNG\xff\x00\xfe";
    $product = Product::create(['price' => 1, 'sku' => 'A', 'thumbnail' => $picture, 'options' => ['ß' => [1.5, null]]]);
    $this->travelTo('2026-02-01 08:00:00');
    $product->update(['price' => 2]);
    $product->forceDelete();
    Product::create(['price' => 9, 'sku' => 'B']);

    $back = AuditService::rollback(lastEntry($product)->id, before: true);

    $row = Product::findOrFail($product->id);
    expect($back->id)->toBe($product->id)
        ->and($row->only('price', 'sku', 'options'))->toBe(['price' => 2, 'sku' => 'A', 'options' => ['ß' => [1.5, null]]])
        ->and($row->created_at->toDateTimeString())->toBe('2026-01-01 08:00:00')
        ->and($row->thumbnail)->toBe($picture)
        ->and(Product::create(['price' => 3])->id)->toBeGreaterThan($product->id + 1);
})->skip(fn () => env('TEST_DB') === 'pgsql', 'bytea needs its own binding on PostgreSQL');

it('goes back past a deletion', function () {
    $voucher = Voucher::create(['amount' => 1]);
    $voucher->update(['amount' => 2]);
    $voucher->update(['amount' => 3]);
    $voucher->delete();

    AuditService::rollback(history($voucher)[1]->id);

    expect(Voucher::sole()->only('id', 'amount', 'cents'))->toBe(['id' => $voucher->id, 'amount' => 2, 'cents' => 200]);
});

it('refuses what it cannot do and changes nothing', function (Closure $entry, string $why, bool $before = false) {
    $voucher = Voucher::create(['amount' => 1]);
    $voucher->update(['amount' => 2]);
    $id = $entry($voucher);
    $state = [DB::table('vouchers')->get()->toJson(), AuditLog::count()];

    expect(fn () => AuditService::rollback($id, $before))->toThrow(RollbackFailed::class, $why)
        ->and([DB::table('vouchers')->get()->toJson(), AuditLog::count()])->toBe($state);
})->with([
    'before it was created' => [fn ($voucher) => history($voucher)[0]->id, 'did not exist', true],
    'to a deletion' => [function ($voucher) {
        $voucher->delete();

        return lastEntry($voucher)->id;
    }, 'deletion itself'],
    'deleted without an entry' => [function ($voucher) {
        DB::table('vouchers')->delete();

        return lastEntry($voucher)->id;
    }, 'not recorded'],
    'an older life of the same key' => [function ($voucher) {
        DB::table('vouchers')->delete();
        Voucher::forceCreate(['id' => $voucher->id, 'amount' => 8]);

        return history($voucher)[1]->id;
    }, 'did not exist'],
    'stopped by a listener' => [function ($voucher) {
        Voucher::saving(fn () => false);

        return history($voucher)[0]->id;
    }, 'listener'],
]);

it('refuses when a unique value is taken by somebody else now', function () {
    $first = Product::create(['sku' => 'A']);
    $first->update(['sku' => 'B']);
    Product::create(['sku' => 'A']);

    expect(fn () => AuditService::rollback(history($first)[0]->id))->toThrow(RollbackFailed::class, 'unique')
        ->and($first->fresh()->sku)->toBe('B');
});

it('leaves excluded and dropped columns alone', function () {
    $product = Product::create(['price' => 1, 'stock' => 1, 'api_key' => 'old']);
    $product->update(['price' => 2, 'stock' => 2, 'api_key' => 'new']);
    Schema::table('products', fn ($table) => $table->dropColumn('stock'));

    AuditService::rollback(history($product)[0]->id);

    expect($product->fresh()->only('price', 'api_key'))->toBe(['price' => 1, 'api_key' => 'new']);
});

it('does not bring back a value of a column that was excluded later', function () {
    $product = Product::create(['price' => 1, 'sku' => 'leaked']);
    $product->update(['price' => 2, 'sku' => 'safe']);
    config(['audit.exclude' => ['sku']]);

    AuditService::rollback(history($product)[0]->id);

    expect($product->fresh()->only('price', 'sku'))->toBe(['price' => 1, 'sku' => 'safe']);
});

it('refuses a type that is not auditable', function () {
    $entry = AuditLog::forceCreate([
        'event' => 'updated', 'auditable_type' => 'App\\Models\\Gone', 'auditable_id' => '1',
        'old_values' => ['a' => 1], 'new_values' => ['a' => 2], 'created_at' => now(),
    ]);

    expect(fn () => AuditService::rollback($entry->id))->toThrow(RollbackFailed::class, 'Gone')
        ->and($entry->diff())->toBe(['a' => ['old' => 1, 'new' => 2]]);
});
