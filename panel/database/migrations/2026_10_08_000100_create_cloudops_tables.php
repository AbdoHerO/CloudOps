<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The CloudOps data model (contracts/README.md, "Panel data model"). A server identity exists from
 * the first migration even though V1 manages one server, so multi-server support is additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('servers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 64)->unique();
            $table->string('agent_socket', 255);
            $table->string('cloudforge_target', 128)->nullable();
            $table->timestamps();
        });

        Schema::create('applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->restrictOnDelete();
            $table->string('slug', 26);
            $table->string('type', 16);
            $table->string('php_version', 8);
            $table->string('node_version', 8)->nullable();
            $table->string('document_root', 16)->default('public');
            $table->string('health_path', 200)->default('/up');
            $table->string('repository_url', 300);
            $table->string('repository_branch', 100);
            $table->string('status', 24)->default('creating');
            $table->timestamps();
            $table->unique(['server_id', 'slug']);
        });

        Schema::create('hostnames', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->string('hostname', 253)->unique();
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
        });

        Schema::create('deployments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->string('agent_deployment_id', 32);
            $table->string('status', 16);
            $table->string('trigger', 16);
            $table->char('commit', 40)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->unique(['application_id', 'agent_deployment_id']);
        });

        Schema::create('audit_events', function (Blueprint $table) {
            $table->id();
            $table->string('actor', 128);
            $table->string('operation', 64);
            $table->string('outcome', 64);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['operation', 'created_at']);
        });

        DB::table('servers')->insert([
            'name' => (string) config('cloudops.server.name', 'local'),
            'agent_socket' => (string) config('cloudops.agent.socket', '/run/cloudops/agent.sock'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_events');
        Schema::dropIfExists('deployments');
        Schema::dropIfExists('hostnames');
        Schema::dropIfExists('applications');
        Schema::dropIfExists('servers');
    }
};
