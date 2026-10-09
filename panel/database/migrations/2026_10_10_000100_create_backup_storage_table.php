<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Off-server backup storage (D-23): the owner's Cloudflare R2 bucket, configured in the panel.
 * The access key id, the secret and the backup recovery key are stored encrypted (Laravel's
 * encrypter, APP_KEY in the panel's private .env, separate from the database). Each backup run
 * records what happened to its off-server copy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_storage', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 16)->default('r2');
            $table->string('account_id', 32)->nullable();
            $table->string('endpoint', 200)->nullable();
            $table->string('bucket', 63)->nullable();
            $table->string('region', 32)->default('auto');
            $table->string('prefix', 200)->nullable();
            $table->text('access_key_id')->nullable(); // encrypted
            $table->string('access_key_hint', 8)->nullable(); // the last characters, to recognise the key
            $table->text('secret_access_key')->nullable(); // encrypted, never shown again
            $table->boolean('enabled')->default(false);
            $table->timestamp('connected_at')->nullable(); // the current settings passed a real test
            $table->timestamp('last_test_at')->nullable();
            $table->boolean('last_test_ok')->nullable();
            $table->string('last_test_message', 500)->nullable();
            $table->timestamp('last_upload_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->unsignedSmallInteger('retention')->default(14); // remote backups kept per website
            $table->string('recipient', 100)->nullable(); // the public half of the backup key
            $table->text('identity')->nullable(); // encrypted: the recovery key (the private half)
            $table->timestamp('key_created_at')->nullable();
            $table->timestamp('key_confirmed_at')->nullable(); // the owner said the recovery key is saved
            $table->unsignedBigInteger('usage_bytes')->nullable();
            $table->unsignedInteger('usage_objects')->nullable();
            $table->timestamp('usage_checked_at')->nullable();
            $table->string('ops_month', 7)->nullable(); // YYYY-MM of the request counters
            $table->unsignedBigInteger('class_a_ops')->default(0);
            $table->unsignedBigInteger('class_b_ops')->default(0);
            $table->decimal('warn_storage_gb', 8, 2)->default(8);
            $table->unsignedBigInteger('warn_class_a')->default(800000);
            $table->unsignedBigInteger('warn_class_b')->default(8000000);
            $table->timestamps();
        });

        Schema::table('backup_runs', function (Blueprint $table): void {
            $table->string('remote_status', 16)->nullable(); // uploaded, failed, skipped
            $table->string('remote_message', 500)->nullable();
            $table->string('remote_sha256', 64)->nullable();
            $table->unsignedBigInteger('remote_size')->nullable();
            $table->timestamp('remote_uploaded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('backup_runs', function (Blueprint $table): void {
            $table->dropColumn(['remote_status', 'remote_message', 'remote_sha256', 'remote_size', 'remote_uploaded_at']);
        });
        Schema::dropIfExists('backup_storage');
    }
};
