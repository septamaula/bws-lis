<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('training_tasks')) {
            Schema::create('training_tasks', function (Blueprint $table) {
                $table->id();
                $table->string('task_code', 50)->unique();
                $table->foreignId('training_class_id')->nullable()->constrained('training_classes')->nullOnDelete();
                $table->foreignId('class_enrollment_id')->nullable()->constrained('class_enrollments')->nullOnDelete();
                $table->unsignedBigInteger('karyawan_id')->nullable();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('participant_name', 150);
                $table->string('participant_nik', 50)->nullable();
                $table->string('title', 255);
                $table->text('notes')->nullable();
                $table->string('file_path', 255)->nullable();
                $table->string('file_name', 255)->nullable();
                $table->date('deadline')->nullable();
                $table->decimal('score', 5, 2)->nullable();
                $table->text('feedback')->nullable();
                $table->string('status', 30)->default('SUBMITTED'); // SUBMITTED | GRADED
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('graded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('graded_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('training_tasks');
    }
};
