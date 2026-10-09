<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Managed domains (M4): a domain such as myshop.com, independent of every other, owned by a
 * hosting account. Its hostnames are the websites' hostnames under it; its certificate and DNS
 * token live on the server (the agent), never here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('domains', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('hosting_account_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('name', 253)->unique();
            $table->string('status', 20)->default('pending'); // Domain::STATES
            $table->string('nameserver_status', 16)->default('unknown'); // cloudflare, other, none, unknown
            $table->string('ssl_status', 16)->default('none'); // none, pending, active, error
            $table->string('dns_status', 16)->default('unknown'); // ok, issues, unknown
            $table->boolean('dns_connected')->default(false); // a Cloudflare DNS token is on the server
            $table->string('cloudflare_zone_id', 32)->nullable();
            $table->string('cloudflare_status', 16)->nullable(); // active, pending, ... (with a DNS token)
            $table->json('nameservers')->nullable();
            $table->string('message', 500)->nullable(); // what to do next, in plain words
            $table->timestamp('checked_at')->nullable();
            // Control proven: a Cloudflare token for this zone only was accepted, or an administrator
            // added or approved it. Until then the domain grants nothing and blocks nobody.
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('domains');
    }
};
