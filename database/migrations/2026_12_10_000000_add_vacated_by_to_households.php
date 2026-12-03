<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LOT-07: a household its last member left takes back that person alone (DF-016; AD-024, A3).
 *
 * Incremental (AD-014): one new column, empty on every household that exists. What is common to a
 * household — its assets valued by hand, the keys by which it splits its expenses — stays with it
 * when its last member leaves; whoever an administrator then put or created there would read it
 * all. The household therefore remembers who left it last (App\Households\Transition), until
 * somebody is a member again.
 *
 * Nothing that exists is marked: a household that was already empty stays open to anybody. It can
 * hold neither an asset nor a key — both tables are born with this lot.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('households', function (Blueprint $table) {
            // The last member to have left, while the household has none; nobody otherwise.
            $table->foreignId('vacated_by')->nullable()->constrained('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('households', function (Blueprint $table) {
            $table->dropConstrainedForeignId('vacated_by');
        });
    }
};
