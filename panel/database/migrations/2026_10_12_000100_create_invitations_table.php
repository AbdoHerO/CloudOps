<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Invitations (M10): an administrator invites a person by email into a hosting account with a
 * role. The invitation link carries a random token that is shown once; only its SHA-256 is
 * stored. It works once, until it expires, and can be revoked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invitations', function (Blueprint $table): void {
            $table->id();
            $table->string('email', 255);
            $table->foreignId('hosting_account_id')->nullable()->constrained()->nullOnDelete();
            $table->string('role', 16)->nullable(); // owner, developer or viewer in that account
            $table->boolean('is_admin')->default(false); // a platform administrator
            $table->char('token_hash', 64)->unique(); // SHA-256 of the token; the token itself is never stored
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->foreignId('accepted_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invitations');
    }
};
