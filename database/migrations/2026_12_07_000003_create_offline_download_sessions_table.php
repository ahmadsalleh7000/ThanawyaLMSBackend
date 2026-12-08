<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offline_download_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lesson_id')->constrained()->cascadeOnDelete();
            $table->string('content_version', 64);
            $table->string('reason', 10);
            $table->boolean('counted');
            $table->dateTime('completed_at')->nullable();
            $table->timestamps();
            // The 30-day download limit counts a student's sessions for one lesson.
            $table->index(['user_id', 'lesson_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offline_download_sessions');
    }
};
