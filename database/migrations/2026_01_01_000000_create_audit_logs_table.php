<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->string('event', 20);
            // Keys are text, so that models with integer, UUID and ULID keys share the table.
            $table->string('auditable_type');
            $table->string('auditable_id', 64);
            $table->string('user_type')->nullable();
            $table->string('user_id', 64)->nullable()->index();
            // Null and not {}: the record did not exist before (old) or does not exist any more (new).
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('url', 1000)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->json('tags')->nullable();
            $table->timestamp('created_at')->index();

            $table->index(['auditable_type', 'auditable_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
