<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Closing of LOT-08 (AD-028): the accesses granted to an account belong to a generation, renewed each time they
 * are revoked (App\Models\User::revokeAccess()). A sign-in that waits for its second factor keeps the generation
 * it was granted in, and ends when the account has left it — whatever the clock says.
 *
 * Incremental (AD-014): one new column, empty on every user that exists. An account whose accesses were never
 * revoked has no generation yet; nothing that exists is rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // A random identifier, or nothing before the first revocation.
            $table->string('auth_generation', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('auth_generation');
        });
    }
};
