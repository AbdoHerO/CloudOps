<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hosting accounts (M10): websites belong to an account, people are members of accounts with a
 * role, and a platform administrator runs the server itself. Existing websites move into a first
 * account and existing users become its owners and administrators: nothing changes for them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hosting_accounts', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100)->unique();
            $table->timestamps();
        });

        Schema::create('hosting_account_user', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('hosting_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 16); // owner, developer or viewer
            $table->timestamps();
            $table->unique(['hosting_account_id', 'user_id']);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('is_admin')->default(false);
        });

        Schema::table('applications', function (Blueprint $table): void {
            // Never null once created by the panel; a website without an account is visible to administrators only.
            $table->foreignId('hosting_account_id')->nullable()->constrained()->restrictOnDelete();
        });

        Schema::table('activity_log', function (Blueprint $table): void {
            $table->foreignId('hosting_account_id')->nullable()->constrained()->nullOnDelete();
        });

        if (DB::table('users')->exists() || DB::table('applications')->exists()) {
            $now = now();
            $account = DB::table('hosting_accounts')->insertGetId(['name' => 'Main', 'created_at' => $now, 'updated_at' => $now]);
            DB::table('applications')->update(['hosting_account_id' => $account]);
            DB::table('activity_log')->whereNotNull('application_id')->update(['hosting_account_id' => $account]);
            DB::table('users')->update(['is_admin' => true]);
            foreach (DB::table('users')->pluck('id') as $user) {
                DB::table('hosting_account_user')->insert(['hosting_account_id' => $account, 'user_id' => $user, 'role' => 'owner', 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('activity_log', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('hosting_account_id');
        });
        Schema::table('applications', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('hosting_account_id');
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('is_admin');
        });
        Schema::dropIfExists('hosting_account_user');
        Schema::dropIfExists('hosting_accounts');
    }
};
