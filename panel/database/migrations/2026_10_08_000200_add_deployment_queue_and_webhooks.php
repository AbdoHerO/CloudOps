<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Phase 7: deployments are queued by the panel (Deploy now, webhooks) before the agent runs them,
 * so a deployment exists before it has an agent id. Webhook secrets are stored encrypted with the
 * panel's APP_KEY; webhook deliveries are kept to refuse a replayed delivery.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->text('webhook_secret')->nullable()->after('repository_branch');
            // Webhook deployments run migrations only when the owner turned this on.
            $table->boolean('migrate_on_deploy')->default(false)->after('webhook_secret');
            $table->string('current_release', 32)->nullable()->after('status');
        });

        Schema::table('deployments', function (Blueprint $table) {
            $table->string('agent_deployment_id', 32)->nullable()->change();
            $table->timestamp('started_at')->nullable()->change();
            $table->string('ref', 255)->after('trigger');
            $table->string('release', 32)->nullable()->after('commit');
            $table->boolean('migrate')->default(false)->after('release');
            $table->boolean('build_assets')->default(true)->after('migrate');
            $table->string('requested_by', 128)->after('build_assets');
            $table->string('error_step', 40)->nullable()->after('requested_by');
            $table->string('error_message', 500)->nullable()->after('error_step');
            $table->json('steps')->nullable()->after('error_message');
            $table->index(['application_id', 'created_at']);
        });

        Schema::create('webhook_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 16);
            $table->string('delivery_id', 100);
            $table->string('event', 64);
            $table->string('outcome', 32);
            $table->foreignId('deployment_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['provider', 'delivery_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_deliveries');
        Schema::table('deployments', function (Blueprint $table) {
            $table->dropIndex(['application_id', 'created_at']);
            $table->dropColumn(['ref', 'release', 'migrate', 'build_assets', 'requested_by', 'error_step', 'error_message', 'steps']);
        });
        Schema::table('applications', function (Blueprint $table) {
            $table->dropColumn(['webhook_secret', 'migrate_on_deploy', 'current_release']);
        });
    }
};
