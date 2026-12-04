<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('auth-logger.table_name', 'auth_logger'), function (Blueprint $table): void {
            $table->id();
            $table->morphs('authenticatable');
            // 255 characters so the column can hold encrypted IP addresses as well.
            $table->string('ip_address', 255)->nullable()->index('auth_logger_ip_address_index');
            $table->text('user_agent')->nullable();
            $table->string('device_fingerprint', 64)->nullable();
            $table->timestamp('login_at')->nullable()->index();
            $table->boolean('login_successful')->default(false);
            $table->boolean('remembered')->default(false);
            $table->boolean('suspicious')->default(false);
            $table->timestamp('logout_at')->nullable();
            $table->boolean('cleared_by_user')->default(false);
            $table->json('location')->nullable();
            $table->timestamp('anonymized_at')->nullable();
            $table->softDeletes();

            $table->index(['authenticatable_type', 'authenticatable_id', 'login_successful', 'ip_address'], 'auth_logger_device_lookup_index');
            $table->index(['authenticatable_type', 'authenticatable_id', 'device_fingerprint'], 'auth_logger_fingerprint_index');
            $table->index(['authenticatable_type', 'authenticatable_id', 'logout_at'], 'auth_logger_active_session_index');
            $table->index(['login_at', 'login_successful'], 'auth_logger_login_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('auth-logger.table_name', 'auth_logger'));
    }
};
