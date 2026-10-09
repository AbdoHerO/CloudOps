<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A new recovery key (D-23): the backup encryption key can be replaced. The previous keys are
 * kept, encrypted like the current one, so that the copies made with them stay readable until the
 * retention removes them. A new key waits as "pending" until the owner confirms it is stored and
 * the panel has proven it through the bucket; only then does it replace the current one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_keys', function (Blueprint $table): void {
            $table->id();
            $table->string('recipient', 100)->unique(); // the public half: the copies made with it name it
            $table->text('identity'); // encrypted: that recovery key (the private half)
            $table->string('origin', 16); // replaced (was the current key) or imported (typed back)
            $table->timestamp('made_at')->nullable(); // when it was made, when known
            $table->timestamp('retired_at')->nullable(); // when it stopped encrypting new copies
            $table->unsignedInteger('copies')->nullable(); // copies in R2 made with it, at the last count
            $table->timestamp('copies_checked_at')->nullable();
            $table->timestamps();
        });
        Schema::table('backup_storage', function (Blueprint $table): void {
            $table->string('pending_recipient', 100)->nullable()->after('key_confirmed_at');
            $table->text('pending_identity')->nullable()->after('pending_recipient'); // encrypted
            $table->timestamp('pending_created_at')->nullable()->after('pending_identity');
            $table->unsignedInteger('current_key_copies')->nullable()->after('pending_created_at');
            $table->unsignedInteger('unknown_key_copies')->nullable()->after('current_key_copies'); // made with a key CloudOps does not have
        });
    }

    public function down(): void
    {
        Schema::table('backup_storage', function (Blueprint $table): void {
            $table->dropColumn(['pending_recipient', 'pending_identity', 'pending_created_at', 'current_key_copies', 'unknown_key_copies']);
        });
        Schema::dropIfExists('backup_keys');
    }
};
