<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * M9: the audit log people read. Each row is one action in plain words ("Uploaded
 * public/logo.png", "Set MAIL_HOST"): who, on which website, from where. Never a value, a
 * password or file contents. audit_events keeps the technical record of every agent call.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_log', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->nullable()->constrained()->nullOnDelete();
            $table->string('website', 32)->nullable(); // the slug, kept after the website is deleted
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('actor', 128); // user:<id>, webhook:github, cli:<name>, scheduler
            $table->string('action', 64); // files.upload, env.set, deploy.start…
            $table->string('summary', 500);
            $table->string('outcome', 16)->default('ok'); // ok or failed
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['application_id', 'created_at']);
            $table->index(['action', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_log');
    }
};
