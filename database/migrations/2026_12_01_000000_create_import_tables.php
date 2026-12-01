<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LOT-03, on top of an installation that holds data (AD-014): nothing existing is rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A removed transfer keeps its lines tied together, so that it comes back whole.
        Schema::table('transfers', function (Blueprint $table) {
            $table->timestamp('removed_at')->nullable();
        });

        // How one user reads the CSV export of one bank (App\Imports\CsvProfile).
        Schema::create('import_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->json('settings');
            $table->timestamps();
            $table->unique(['user_id', 'name']);
        });

        Schema::create('imports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('account_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->string('filename');
            $table->string('format');                    // csv or ofx
            $table->char('source_hash', 64);             // SHA-256 of the file, to recognise it later
            $table->text('source')->nullable();          // the file itself (base64), kept only while the import is a draft
            $table->string('profile_name')->nullable();
            $table->json('settings')->nullable();        // the CSV settings used, as they were
            $table->string('status')->default('draft');  // draft, confirmed or cancelled
            $table->bigInteger('statement_balance_cents')->nullable();
            $table->date('statement_balance_on')->nullable();
            $table->timestamp('previewed_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users');
            // Those of its references that several transactions carried when it was confirmed: what
            // an import proved about them stays, even cancelled, when nothing else of it counts.
            $table->json('repeated_references')->nullable();
            $table->timestamps();
            $table->index(['account_id', 'status']);
        });
        DB::statement("alter table imports add constraint imports_status_is_known check (status in ('draft', 'confirmed', 'cancelled'))");

        // One line of the file: what the bank said, how it compares with the register, what was decided.
        Schema::create('import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('import_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->date('booked_on')->nullable();
            $table->bigInteger('amount_cents')->nullable();
            $table->string('label')->default('');
            $table->string('reference')->nullable();
            $table->json('raw');
            $table->string('error')->nullable();
            $table->string('classification')->nullable();   // App\Enums\RowMatch, as last shown to the user
            $table->json('candidates')->nullable();          // identifiers of the transactions it may correspond to
            $table->string('decision')->nullable();          // create, match or skip, when the user chose
            $table->string('outcome')->nullable();           // App\Enums\RowOutcome, once the import is confirmed
            // The transaction chosen, then the one created or matched. Transactions are never erased
            // (AD-011): the line of a statement always finds what it became.
            $table->foreignUuid('transaction_id')->nullable()->constrained();
            $table->unique(['import_id', 'position']);
            $table->index('transaction_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_rows');
        Schema::dropIfExists('imports');
        Schema::dropIfExists('import_profiles');
        Schema::table('transfers', function (Blueprint $table) {
            $table->dropColumn('removed_at');
        });
    }
};
