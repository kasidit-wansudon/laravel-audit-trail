<?php

use Audit\Http\AuditLogController;
use Illuminate\Support\Facades\Route;

Route::controller(AuditLogController::class)->group(function () {
    Route::get('/', 'index');
    Route::get('model/{type}/{id}', 'forModel');
    Route::delete('purge', 'purge');
    Route::get('{id}', 'show')->where('id', '[0-9]{1,18}');
    Route::post('{id}/rollback', 'rollback')->where('id', '[0-9]{1,18}');
});
