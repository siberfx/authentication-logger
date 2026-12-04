<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Brings a table created by an earlier version of the package up to the 9.x schema.
 * Every step is guarded, so on a fresh install (where the create migration already
 * builds the full schema) this migration does nothing.
 */
return new class extends Migration
{
    /**
     * @var array<string, list<string>>
     */
    private array $indexes = [
        'auth_logger_ip_address_index' => ['ip_address'],
        'auth_logger_fingerprint_index' => ['authenticatable_type', 'authenticatable_id', 'device_fingerprint'],
        'auth_logger_active_session_index' => ['authenticatable_type', 'authenticatable_id', 'logout_at'],
        'auth_logger_login_status_index' => ['login_at', 'login_successful'],
    ];

    public function up(): void
    {
        $name = $this->table();

        if (! Schema::hasTable($name)) {
            return;
        }

        Schema::table($name, function (Blueprint $table) use ($name): void {
            if (! Schema::hasColumn($name, 'device_fingerprint')) {
                $table->string('device_fingerprint', 64)->nullable()->after('user_agent');
            }

            if (! Schema::hasColumn($name, 'remembered')) {
                $table->boolean('remembered')->default(false)->after('login_successful');
            }

            if (! Schema::hasColumn($name, 'suspicious')) {
                $table->boolean('suspicious')->default(false)->after('remembered');
            }

            if (! Schema::hasColumn($name, 'anonymized_at')) {
                $table->timestamp('anonymized_at')->nullable();
            }

            if (! Schema::hasColumn($name, 'deleted_at')) {
                $table->softDeletes();
            }
        });

        // Widen the column so it can hold encrypted IP addresses.
        Schema::table($name, function (Blueprint $table): void {
            $table->string('ip_address', 255)->nullable()->change();
        });

        foreach ($this->indexes as $index => $columns) {
            if (! Schema::hasIndex($name, $index)) {
                Schema::table($name, fn (Blueprint $table) => $table->index($columns, $index));
            }
        }
    }

    public function down(): void
    {
        $name = $this->table();

        if (! Schema::hasTable($name)) {
            return;
        }

        foreach (array_keys($this->indexes) as $index) {
            if (Schema::hasIndex($name, $index)) {
                Schema::table($name, fn (Blueprint $table) => $table->dropIndex($index));
            }
        }

        $columns = array_values(array_filter(
            ['device_fingerprint', 'remembered', 'suspicious', 'anonymized_at', 'deleted_at'],
            fn (string $column) => Schema::hasColumn($name, $column),
        ));

        if ($columns !== []) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn($columns));
        }
    }

    private function table(): string
    {
        return config('auth-logger.table_name', 'auth_logger');
    }
};
