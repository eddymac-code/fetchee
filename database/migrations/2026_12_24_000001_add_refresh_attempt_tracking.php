<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('refresh_runs', function (Blueprint $table): void {
            $table->timestamp('last_enqueued_at')->nullable()->after('queued_at');
            $table->timestamp('last_started_at')->nullable()->after('last_enqueued_at');
            $table->string('queue_name')->nullable()->after('username');
        });

        Schema::create('refresh_attempts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('refresh_run_id');
            $table->unsignedInteger('attempt_number');
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->string('outcome')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('error_code')->nullable();
            $table->unsignedInteger('retry_delay')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->foreign('refresh_run_id')->references('id')->on('refresh_runs')->cascadeOnDelete();
            $table->index(['refresh_run_id', 'attempt_number']);
        });

        Schema::table('profiles', function (Blueprint $table): void {
            $table->index(['next_refresh_at', 'pending_until'], 'profiles_refresh_due_idx');
        });

        // Existing runs are treated as having been enqueued at their original time.
        DB::table('refresh_runs')->whereNull('last_enqueued_at')->update([
            'last_enqueued_at' => DB::raw('queued_at'),
        ]);
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table): void {
            $table->dropIndex('profiles_refresh_due_idx');
        });

        Schema::dropIfExists('refresh_attempts');

        Schema::table('refresh_runs', function (Blueprint $table): void {
            $table->dropColumn(['last_started_at', 'last_enqueued_at', 'queue_name']);
        });
    }
};
