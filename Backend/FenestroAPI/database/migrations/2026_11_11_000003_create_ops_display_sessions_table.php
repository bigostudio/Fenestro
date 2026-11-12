<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operations Dashboard TV sessions. A TV signs in ONCE with the display access key and receives an opaque
 * session token; only the token's SHA-256 is stored here, bound to the key it was opened with. The raw key is
 * never kept in the TV browser. Changing or revoking the key ends every session (key_id no longer active).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ops_display_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('key_id')->constrained('ops_display_keys')->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ops_display_sessions');
    }
};
