<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Phase 11: queued backups and restores (the agent keeps the backups themselves), and the
 * results of the periodic health checks.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16); // backup or restore
            $table->string('backup_id', 32)->nullable();
            $table->string('status', 16); // pending, running, successful, failed
            $table->string('message', 500)->nullable();
            $table->string('requested_by', 128);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['application_id', 'created_at']);
        });

        Schema::create('health_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->boolean('healthy');
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedInteger('response_ms')->nullable();
            $table->unsignedTinyInteger('workers_expected')->default(0);
            $table->unsignedTinyInteger('workers_active')->default(0);
            $table->string('detail', 200)->nullable();
            $table->timestamp('checked_at')->useCurrent();
            $table->index(['application_id', 'checked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('health_checks');
        Schema::dropIfExists('backup_runs');
    }
};
