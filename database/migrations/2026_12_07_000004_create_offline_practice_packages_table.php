<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offline_practice_packages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('training_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained('users')->cascadeOnDelete();
            $table->json('question_snapshot');
            $table->unsignedSmallInteger('duration_minutes')->nullable();
            $table->foreignId('submitted_attempt_id')->nullable()->constrained('training_attempts')->nullOnDelete();
            $table->uuid('client_submission_id')->nullable()->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offline_practice_packages');
    }
};
