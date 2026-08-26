<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('correction_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->date('work_date');
            $table->json('before_punches');
            $table->json('after_punches');
            $table->text('reason');
            $table->string('status')->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_comment')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'work_date']);
        });

        // 同一勤務日に pending は1件 (state-machines.md)。部分一意インデックスは
        // SQLite / PostgreSQL の両方でサポートされる。
        DB::statement(
            "CREATE UNIQUE INDEX correction_requests_pending_unique
             ON correction_requests (user_id, work_date)
             WHERE status = 'pending'"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('correction_requests');
    }
};
