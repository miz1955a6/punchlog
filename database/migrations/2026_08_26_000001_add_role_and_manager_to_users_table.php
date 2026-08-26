<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role')->default('employee')->after('password');
            $table->foreignId('manager_id')->nullable()->after('role')->index()
                ->constrained('users')->restrictOnDelete();
            $table->timestamp('deactivated_at')->nullable()->after('manager_id');
        });

        // 自己参照禁止 (ADR-0009)。SQLite は ALTER で CHECK を追加できないため
        // PostgreSQL のみ DB 制約とし、アプリ層の検証を正とする (er-diagram.md)。
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE users ADD CONSTRAINT users_manager_not_self CHECK (manager_id <> id)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_manager_not_self');
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('manager_id');
            $table->dropColumn(['role', 'deactivated_at']);
        });
    }
};
