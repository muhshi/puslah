<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bulk_export_tasks', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid', 36)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 16);
            $table->string('status', 24)->default('queued');
            $table->unsignedInteger('total_records');
            $table->unsignedInteger('processed_records')->default(0);
            $table->unsignedTinyInteger('progress_percent')->default(0);
            $table->string('current_stage', 255)->nullable();
            $table->string('file_path', 500)->nullable();
            $table->string('file_name', 255)->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->text('error_message')->nullable();
            $table->json('record_ids');
            $table->boolean('is_dismissed')->default(false);
            $table->timestamp('auto_downloaded_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['user_id', 'is_dismissed', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bulk_export_tasks');
    }
};
