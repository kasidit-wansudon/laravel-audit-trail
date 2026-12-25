<?php

namespace Audit\Tests;

use Audit\AuditServiceProvider;
use Audit\Traits\Auditable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;

class Product extends Model
{
    use Auditable, SoftDeletes;

    protected $guarded = [];

    protected $casts = ['is_active' => 'boolean', 'options' => 'array', 'supplier_token' => 'encrypted'];

    protected array $auditExclude = ['api_key'];
}

class Voucher extends Model
{
    use Auditable, HasUuids;

    public $timestamps = false;

    protected $guarded = [];
}

class Admin extends Authenticatable
{
    use Auditable;

    protected $table = 'admins';

    protected $guarded = [];
}

abstract class Shop extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [AuditServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', env('TEST_DB', 'testing'));
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('auth.providers.users.model', Admin::class);
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::open();
    }

    public static function open(): void
    {
        Schema::dropAllTables();
        (include __DIR__.'/../database/migrations/2026_01_01_000000_create_audit_logs_table.php')->up();

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('sku')->nullable()->unique();
            $table->integer('price')->default(0);
            $table->integer('stock')->default(10);
            $table->boolean('is_active')->default(true);
            $table->json('options')->nullable();
            $table->binary('thumbnail')->nullable();
            $table->string('api_key')->nullable();
            $table->text('supplier_token')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('vouchers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->integer('amount');
            $table->integer('cents')->storedAs('amount * 100');
        });
        Schema::create('admins', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('password')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
    }
}
