<?php

/*
 * One of the competing processes of RaceTest. It loads the product once and keeps that stale model.
 * Usage: writer.php <base64 json of the database config> <start time> <product id> <writer number>
 */

use Audit\AuditServiceProvider;
use Audit\Tests\Product;
use Orchestra\Testbench\Foundation\Application;

require __DIR__.'/../vendor/autoload.php';
require __DIR__.'/Shop.php';

[, $database, $start, $id, $writer] = $argv;

Application::create(options: ['extra' => ['providers' => [AuditServiceProvider::class]]]);
config(['database.default' => 'race', 'database.connections.race' => json_decode(base64_decode($database), true)]);

$product = Product::findOrFail($id);
usleep(max(0, (int) (((float) $start - microtime(true)) * 1e6)));

for ($round = 1; $round <= 15; $round++) {
    $product->update(['price' => $writer * 1000 + $round]);
    $product->increment('stock');
}
