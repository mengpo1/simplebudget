<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bank register (AD-002, AD-003): one row per bank line, signed amounts in integer cents.
 * The rules these tables implement are in docs/FINANCE.md.
 *
 * Accounts, transactions and transfers are identified by random UUIDs (AD-009): their identifiers
 * appear in pages and addresses, and must not tell how many others exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            // Set for a joint account shared with that household; null for a private account.
            $table->foreignId('household_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('type');
            // Opening balance: an amount and its date, or nothing at all (unknown is not zero).
            $table->bigInteger('opening_balance_cents')->nullable();
            $table->date('opening_balance_on')->nullable();
            // An archived account keeps all its history; it only stops receiving new lines.
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
        DB::statement(
            'ALTER TABLE accounts ADD CONSTRAINT accounts_opening_balance_is_dated '
            .'CHECK ((opening_balance_cents IS NULL) = (opening_balance_on IS NULL))'
        );

        // An internal transfer: one or two transactions ("legs"). Unconfirmed = still a hypothesis.
        // Only the person who declared it sees this row and may confirm or undo it.
        Schema::create('transfers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('account_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('transfer_id')->nullable()->constrained()->nullOnDelete();
            // "ordinary", or "adjustment": a correction recorded to match an observed bank balance.
            $table->string('kind')->default('ordinary');
            $table->bigInteger('amount_cents');
            $table->date('booked_on');
            $table->string('label');
            $table->timestamps();
            // Removing a line hides it and can be undone; it is never erased (AD-011).
            $table->softDeletes();
            $table->index(['account_id', 'booked_on']);
            $table->unique(['transfer_id', 'account_id']); // at most one leg of a transfer per account
        });

        // What a line was after each creation, change, removal and restoration, and who did it.
        Schema::create('transaction_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('transaction_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('action');
            $table->foreignUuid('account_id')->constrained()->restrictOnDelete();
            $table->bigInteger('amount_cents');
            $table->date('booked_on');
            $table->string('label');
            $table->timestamp('created_at');
            $table->index(['transaction_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transaction_versions');
        Schema::dropIfExists('transactions');
        Schema::dropIfExists('transfers');
        Schema::dropIfExists('accounts');
    }
};
