<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('profiles', function (Blueprint $t) {
            $t->id();
            $t->string('username')->unique();
            $t->unsignedBigInteger('likes')->nullable();
            $t->unsignedBigInteger('revision')->nullable();
            $t->json('data')->nullable();
            foreach (['last_attempt_at', 'last_success_at', 'last_error_at', 'next_refresh_at', 'pending_until'] as $c) {
                $t->timestamp($c)->nullable();
            }
            $t->string('last_error')->nullable();
            $t->timestamps();
        });
        Schema::create('refresh_runs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('username')->index();
            $t->unsignedInteger('attempts')->default(0);
            $t->unsignedInteger('failures')->default(0);
            $t->string('outcome')->nullable();
            $t->timestamp('queued_at');
            $t->timestamp('finished_at')->nullable();
        });
    }
};
