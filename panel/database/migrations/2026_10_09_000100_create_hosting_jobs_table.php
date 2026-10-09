<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * M7: hosting jobs. Long operations (securing a domain, issuing or renewing certificates,
 * extracting an archive, importing a website) run in the queue and report a stage and a
 * progress. params and result hold safe metadata only: never a secret, never file contents.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hosting_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 40);
            $table->string('status', 16)->default('queued'); // queued, running, successful, failed, cancelled
            $table->string('resource', 255); // what it acts on, for display: a domain, a website, a path
            $table->string('stage', 160)->nullable();
            $table->unsignedTinyInteger('progress')->nullable(); // 0-100 when meaningful
            $table->json('params')->nullable();
            $table->json('result')->nullable();
            $table->string('error', 500)->nullable(); // plain-language reason
            $table->text('error_detail')->nullable(); // technical detail, for administrators
            $table->string('requested_by', 128);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
            $table->index(['application_id', 'created_at']);
            $table->index(['type', 'resource', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hosting_jobs');
    }
};
