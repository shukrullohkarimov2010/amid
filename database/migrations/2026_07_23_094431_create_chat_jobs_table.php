<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('query', 4000);
            $table->text('response')->nullable();
            $table->json('metadata')->nullable();
            $table->string('status', 32)->default('queued')
                ->comment('queued, processing, completed, failed');
            $table->string('error_message', 1000)->nullable();
            $table->integer('position')->default(0)->comment('Position in queue');
            $table->integer('execution_time_ms')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_jobs');
    }
};
