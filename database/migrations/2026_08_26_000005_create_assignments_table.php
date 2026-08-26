<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('client_name');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->unsignedInteger('settlement_min_hours')->nullable();
            $table->unsignedInteger('settlement_max_hours')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'starts_on']);
        });

        // 期間の整合と重複禁止 (er-diagram.md)。EXCLUDE 制約は PostgreSQL のみ。
        // SQLite(開発・テスト)ではアプリ層の検証を正とする。
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE assignments ADD CONSTRAINT assignments_period_check CHECK (ends_on IS NULL OR starts_on <= ends_on)');
            DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');
            DB::statement(
                "ALTER TABLE assignments ADD CONSTRAINT assignments_no_overlap
                 EXCLUDE USING gist (
                     user_id WITH =,
                     daterange(starts_on, COALESCE(ends_on, 'infinity'::date), '[]') WITH &&
                 )"
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('assignments');
    }
};
