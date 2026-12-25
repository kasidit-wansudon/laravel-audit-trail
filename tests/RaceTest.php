<?php

use Audit\AuditLog;
use Audit\AuditService;
use Audit\Tests\Product;
use Audit\Tests\Shop;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

it('keeps an unbroken chain when several processes change one row', function () {
    if (DB::getDriverName() === 'sqlite') {
        $file = tempnam(sys_get_temp_dir(), 'audit');
        config(['database.connections.race' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'busy_timeout' => 20000]]);
        DB::setDefaultConnection('race');
        Shop::open();
    }

    $product = Product::create(['price' => 0, 'stock' => 0]);
    $config = base64_encode(json_encode(Arr::except(DB::connection()->getConfig(), 'name')));
    $start = (string) (microtime(true) + 1.5);

    $writers = collect(range(1, 4))->map(function (int $writer) use ($config, $start, $product) {
        $process = new Process([PHP_BINARY, __DIR__.'/writer.php', $config, $start, $product->id, $writer]);
        $process->start();

        return $process;
    });
    $writers->each(function (Process $process) {
        $process->wait();
        expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput());
    });

    $price = $stock = 0;
    foreach (AuditLog::forModel($product)->where('event', 'updated')->oldest()->get() as $entry) {
        // Every old value is the new value of the entry before it.
        expect($entry->old_values)->toBe(array_intersect_key(compact('price', 'stock'), $entry->new_values));
        ['price' => $price, 'stock' => $stock] = $entry->new_values + compact('price', 'stock');
    }

    expect($stock)->toBe(4 * 15)->and($product->fresh()->only('price', 'stock'))->toBe(compact('price', 'stock'));

    if (isset($file)) {
        DB::disconnect();
        array_map('unlink', glob("$file*"));
    }
});

it('sees what others committed after a long transaction has begun', function () {
    $product = Product::create(['price' => 100]);
    $product->update(['stock' => 3]);
    config(['database.connections.colleague' => Arr::except(DB::connection()->getConfig(), 'name')]);

    DB::transaction(function () use ($product) {
        Product::count(); // MySQL answers plain reads from this moment on
        Product::on('colleague')->find($product->id)->update(['price' => 200]);
        $product->update(['price' => 200]); // no change any more, so no entry

        expect(AuditLog::forModel($product)->lockForUpdate()->oldest()->get()->map->diff()->slice(2)->values()->all())
            ->toBe([['price' => ['old' => 100, 'new' => 200]]]);

        AuditService::rollback(AuditLog::forModel($product)->oldest()->skip(1)->first()->id);
    });

    expect($product->fresh()->only('price', 'stock'))->toBe(['price' => 100, 'stock' => 3]);
})->skip(fn () => ! in_array(env('TEST_DB'), ['mysql', 'pgsql'], true), 'needs a database with several connections');
