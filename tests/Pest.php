<?php

use Audit\AuditLog;
use Audit\Tests\Shop;
use Illuminate\Database\Eloquent\Model;

require_once __DIR__.'/Shop.php';

pest()->extend(Shop::class)->in(__DIR__);

/** Every entry of a record, oldest first. */
function history(Model $model): array
{
    return AuditLog::forModel($model)->oldest()->get()->all();
}

function lastEntry(Model $model): AuditLog
{
    return AuditLog::forModel($model)->latest()->firstOrFail();
}

function events(Model $model): array
{
    return array_column(history($model), 'event');
}
