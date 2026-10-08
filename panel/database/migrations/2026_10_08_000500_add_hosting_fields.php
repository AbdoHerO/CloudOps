<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Hosting lifecycle: a display name next to the slug, and the queue workers and scheduler chosen
 * at creation, started after the first successful deployment (they need a live release).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->string('name', 80)->nullable()->after('slug');
            $table->unsignedTinyInteger('initial_workers')->nullable()->after('migrate_on_deploy');
            $table->boolean('initial_scheduler')->nullable()->after('initial_workers');
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->dropColumn(['name', 'initial_workers', 'initial_scheduler']);
        });
    }
};
