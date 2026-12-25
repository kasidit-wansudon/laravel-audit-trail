<?php

/*
 * A price import goes wrong and is taken back. Runs in a throw-away SQLite database:
 *
 *     composer install && php examples/wrong_import.php
 */

use Audit\AuditLog;
use Audit\AuditService;
use Audit\AuditServiceProvider;
use Audit\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\Foundation\Application;

require __DIR__.'/../vendor/autoload.php';

class Product extends Model
{
    use Auditable;

    public $timestamps = false;

    protected $guarded = [];

    protected array $auditExclude = ['api_key'];
}

Application::create(options: ['extra' => ['providers' => [AuditServiceProvider::class]]]);
config(['database.default' => 'testing']);
Artisan::call('migrate', ['--force' => true]);
Schema::create('products', function (Blueprint $table) {
    $table->id();
    $table->string('name');
    $table->integer('price');
    $table->string('api_key')->nullable();
});

function table(string $title): void
{
    echo "\n$title\n";
    Product::all()->each(fn ($product) => printf("  %-8s %5d\n", $product->name, $product->price));
}

$tea = Product::create(['name' => 'Tea', 'price' => 120, 'api_key' => 'never logged']);
$coffee = Product::create(['name' => 'Coffee', 'price' => 180]);
$cocoa = Product::create(['name' => 'Cocoa', 'price' => 150]);
$tea->update(['price' => 125]);
table('Before');

AuditService::tagged('import-42', function () use ($tea, $coffee, $cocoa) {
    $tea->update(['price' => 12500]);
    $coffee->update(['price' => 18000]);
    $cocoa->delete();
});
$coffee->update(['name' => 'Espresso']);
table('After import-42 (and a new name for the coffee)');

// The import touched every product once, so the state before its entry is the state before the import.
foreach (AuditLog::tagged('import-42')->latest()->get() as $entry) {
    AuditService::rollback($entry->id, before: true);
}
table('After the rollback. The new name was given later, so it is gone as well');

echo "\nHistory of the tea\n";
foreach (AuditLog::forModel($tea)->oldest()->get() as $entry) {
    printf("  #%-3d %-8s %-32s %s\n", $entry->id, $entry->event, json_encode($entry->diff()['price']), implode(', ', $entry->tags ?? []));
}
