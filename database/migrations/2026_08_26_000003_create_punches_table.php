<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('punches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('type');
            $table->timestamp('punched_at');
            $table->date('work_date');
            $table->string('source')->default('web');
            $table->string('work_location');
            $table->foreignId('correction_request_id')->nullable()->index()
                ->constrained('correction_requests')->restrictOnDelete();
            $table->softDeletes();
            $table->timestamps();

            $table->index(['user_id', 'work_date']);
        });

        // 二重打刻防止 (er-diagram.md): 有効打刻に対し clock_in / clock_out は
        // 勤務日ごとに1件。break 系は回数不定のため対象外(アプリ層で直列化)。
        DB::statement(
            "CREATE UNIQUE INDEX punches_daily_bound_unique
             ON punches (user_id, work_date, type)
             WHERE deleted_at IS NULL AND type IN ('clock_in', 'clock_out')"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('punches');
    }
};
