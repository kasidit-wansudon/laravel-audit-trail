<?php

use Audit\AuditLog;
use Audit\AuditService;
use Audit\Tests\Admin;
use Audit\Tests\Product;
use Audit\Tests\Voucher;
use Illuminate\Database\Eloquent\Casts\AsEncryptedCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

it('records the life of a record', function () {
    $product = Product::create(['price' => 500]);
    $product->update(['price' => 999]);
    $product->delete();
    $product->restore();
    $product->forceDelete();

    expect(events($product))->toBe(['created', 'updated', 'deleted', 'restored', 'deleted']);

    [$created, $updated, $trashed, , $gone] = history($product);
    expect($created->old_values)->toBeNull()
        ->and($updated->diff())->toBe(['price' => ['old' => 500, 'new' => 999]])
        ->and(array_keys($trashed->diff()))->toBe(['deleted_at'])
        ->and($gone->new_values)->toBeNull()
        ->and($gone->old_values['price'])->toBe(999);
});

it('knows the defaults of the database although the model does not', function () {
    $product = Product::create(['price' => 1]);
    expect($product->stock)->toBeNull();

    $product->update(['stock' => 7]);

    expect(lastEntry($product)->diff())->toBe(['stock' => ['old' => 10, 'new' => 7]]);
});

it('takes the old value from the database, not from a model that was loaded earlier', function () {
    $mine = Product::create(['price' => 100]);
    $theirs = Product::find($mine->id);

    $theirs->update(['price' => 200]);
    $mine->update(['price' => 300]);

    expect(lastEntry($mine)->diff())->toBe(['price' => ['old' => 200, 'new' => 300]]);
});

it('writes nothing when nothing changed', function () {
    $product = Product::create(['price' => 100]);
    $stale = Product::find($product->id);
    $product->update(['price' => 200]);

    $stale->update(['price' => 200]); // dirty in memory, but the row has that price already
    $product->touch();
    $product->save();

    expect(events($product))->toBe(['created', 'updated']);
});

it('records increments and quiet saves', function () {
    $product = Product::create(['price' => 100]);
    $product->refresh()->increment('stock', 5);
    $product->price = 150;
    $product->saveQuietly();
    $product->deleteQuietly();

    [, $stock, $price, $deleted] = history($product);
    expect($stock->diff())->toBe(['stock' => ['old' => 10, 'new' => 15]])
        ->and($price->diff())->toBe(['price' => ['old' => 100, 'new' => 150]])
        ->and($deleted->event)->toBe('deleted');
});

it('keeps the order when a listener saves the model again', function () {
    Product::updated(function (Product $product) {
        if ($product->price > 1000 && $product->is_active) {
            $product->update(['is_active' => false]);
        }
    });

    $product = Product::create(['price' => 100, 'is_active' => true]);
    $product->update(['price' => 2000]);

    [, $first, $second] = history($product);
    expect($first->diff())->toBe(['price' => ['old' => 100, 'new' => 2000]])
        ->and($second->diff())->toBe(['is_active' => ['old' => true, 'new' => false]]);
});

it('has no entry for a change that a listener or a rollback has stopped', function () {
    $product = Product::create(['price' => 100]);

    try {
        DB::transaction(function () use ($product) {
            $product->update(['price' => 200]);
            throw new Exception('no');
        });
    } catch (Exception) {
    }

    Product::updating(fn () => false);
    Product::deleting(fn () => false);
    $product->update(['price' => 300]);
    $product->delete();

    expect(events($product))->toBe(['created'])->and($product->fresh()->price)->toBe(100);
});

it('does not let a change through that cannot be recorded', function (Closure $write) {
    $product = Product::create(['price' => 100, 'stock' => 10]);
    Schema::rename('audit_logs', 'elsewhere');

    expect(fn () => $write($product))->toThrow(PDOException::class);

    $rows = DB::table('products')->get(['price', 'stock', 'deleted_at']);
    expect($rows)->toHaveCount(1)->and((array) $rows[0])->toBe(['price' => 100, 'stock' => 10, 'deleted_at' => null]);
})->with([
    'insert' => fn () => Product::create(['price' => 1]),
    'update' => fn (Product $product) => $product->update(['price' => 1]),
    'increment' => fn (Product $product) => $product->increment('stock'),
    'delete' => fn (Product $product) => $product->delete(),
    'force delete' => fn (Product $product) => $product->forceDelete(),
    // Newer Laravel versions only. MySQL cannot do the second one.
    ...method_exists(Model::class, 'incrementOrDecrementEach')
        ? ['increment each' => fn (Product $product) => $product->incrementEach(['stock' => 1, 'price' => 1])] : [],
    ...method_exists(Model::class, 'saveOrIgnore') && env('TEST_DB') !== 'mysql'
        ? ['insert or ignore' => fn () => (new Product(['price' => 1]))->saveOrIgnore()] : [],
]);

it('never writes excluded, encrypted and hashed columns', function () {
    $product = Product::create(['price' => 1, 'api_key' => 'k-1', 'supplier_token' => 't-1']);
    $product->update(['api_key' => 'k-2']);
    $product->update(['supplier_token' => 't-2', 'price' => 2]);
    $product->forceDelete();
    Admin::create(['name' => 'Ada', 'password' => 'secret'])->update(['password' => 'secret2']);

    expect(events($product))->toBe(['created', 'updated', 'deleted']);
    $log = DB::table('audit_logs')->get()->toJson();
    foreach (['k-1', 'k-2', 'api_key', 'supplier_token', 'password', 'secret'] as $forbidden) {
        expect($log)->not->toContain($forbidden);
    }
});

it('recognises secrets by their cast', function (string $cast) {
    expect((new Product)->mergeCasts(['sku' => $cast])->auditExcluded())->toContain('sku');
})->with(['hashed', 'encrypted', 'encrypted:array', AsEncryptedCollection::class]);

it('hides a column that was excluded only later', function () {
    $product = Product::create(['price' => 1]);
    config(['audit.exclude' => ['price']]);

    expect(lastEntry($product)->new_values)->toHaveKey('price')
        ->and(lastEntry($product)->diff())->not->toHaveKey('price');
});

it('names the user and the request', function () {
    Route::post('products', fn () => Product::create(['price' => 1]))->name('products');
    $ada = AuditService::withoutAuditing(fn () => Admin::create(['name' => 'Ada']));

    $this->actingAs($ada)->withHeader('User-Agent', "Bad\xff".str_repeat('ä', 600))
        ->post('products?token=s3cret', [], ['REMOTE_ADDR' => '203.0.113.1'])->assertCreated();

    $entry = AuditLog::sole();
    expect($entry->user->is($ada))->toBeTrue()
        ->and($entry->url)->toBe('http://localhost/products')
        ->and($entry->ip_address)->toBe('203.0.113.1')
        ->and($entry->user_agent)->toStartWith('Bad?ä')->and(mb_strlen($entry->user_agent))->toBe(500);
});

it('claims no request and no user for commands and workers', function () {
    $entry = lastEntry(Product::create(['price' => 1]));

    expect([$entry->user_id, $entry->url, $entry->ip_address, $entry->user_agent])->each->toBeNull();
});

it('tags what happens inside a callback, also after an exception', function () {
    AuditService::tagged('import-42', function () {
        Product::create(['price' => 1]);
        AuditService::tagged(['fix', 'import-42'], fn () => Product::create(['price' => 2]));
    });
    rescue(fn () => AuditService::tagged('broken', fn () => throw new Exception), report: false);
    $last = Product::create(['price' => 3]);

    expect(AuditLog::tagged('import-42')->count())->toBe(2)
        ->and(AuditLog::tagged('fix')->sole()->tags)->toBe(['import-42', 'fix'])
        ->and(lastEntry($last)->tags)->toBeNull();
});

it('can be paused, and comes back after an exception', function () {
    rescue(fn () => AuditService::withoutAuditing(function () {
        Product::create(['price' => 1]);
        throw new Exception;
    }), report: false);
    expect(AuditLog::count())->toBe(0);

    Product::create(['price' => 2]);
    expect(AuditLog::count())->toBe(1);
});

it('works with uuid keys', function () {
    $voucher = Voucher::create(['amount' => 5]);
    $voucher->update(['amount' => 6]);

    expect(events($voucher))->toBe(['created', 'updated'])
        ->and(lastEntry($voucher)->auditable_id)->toBe($voucher->id)
        ->and($voucher->auditLogs()->count())->toBe(2);
});

it('does not let anybody edit the log through the model', function () {
    $entry = lastEntry(Product::create(['price' => 1]));

    expect(fn () => $entry->update(['event' => 'updated']))->toThrow(LogicException::class)
        ->and(fn () => $entry->delete())->toThrow(LogicException::class)
        ->and($entry->fresh()->event)->toBe('created');
});

it('finds the entries of one record or of many through the relation', function () {
    $products = [Product::create(['price' => 1]), Product::create(['price' => 2])];
    $products[1]->update(['price' => 3]);

    expect($products[1]->auditLogs()->latest()->first()->event)->toBe('updated')
        ->and($products[1]->auditLogs()->getBindings())->toContain((string) $products[1]->id)
        ->and(Product::with('auditLogs')->orderBy('id')->get()->map->auditLogs->map->count()->all())->toBe([1, 2]);
});
