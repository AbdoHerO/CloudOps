<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// CloudOps fixture: what the database, queue-worker and scheduler tests observe.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixture_items', function (Blueprint $table) {
            $table->id();
            $table->string('label', 100);
            $table->timestamps();
        });
        Schema::create('fixture_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('token', 64)->unique();
            $table->unsignedInteger('uid');
            $table->string('user', 64);
            $table->string('release', 40);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('processed_at')->nullable();
        });
        Schema::create('fixture_ticks', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('uid');
            $table->string('user', 64);
            $table->string('release', 40);
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fixture_ticks');
        Schema::dropIfExists('fixture_jobs');
        Schema::dropIfExists('fixture_items');
    }
};
