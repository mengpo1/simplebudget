<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LOT-07: how a household splits its common expenses between its members (DF-017, DF-027, AD-024, D).
 *
 * Incremental (AD-014): four new tables, nothing that exists is changed. What is kept is what
 * people decided — dated keys, and the split a person gave one line —, in hundredths of a percent.
 * No part of any line is stored, and no snapshot: the part of each member is worked out again, each
 * time, from the register and these decisions. A split is no line of the register and makes none.
 */
return new class extends Migration
{
    /** A whole: 100 %, in hundredths of a percent (App\Households\Split::WHOLE). */
    private const WHOLE = 10_000;

    public function up(): void
    {
        // The keys of a household, one after the other: each holds from its first day until the day before
        // the next one. A key is never changed nor erased: defining another one for the same first day
        // replaces it, and it stays readable. An entry without any share closes the key before it: written
        // when a member arrives or leaves, by nobody, it leaves the lines from that day on unsplit.
        Schema::create('split_keys', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('household_id')->constrained()->restrictOnDelete();
            $table->date('starts_on');
            $table->string('reason');                           // defined, member_joined or member_left
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('replaced_at')->nullable();
            $table->foreignId('replaced_by')->nullable()->constrained('users')->restrictOnDelete();   // nobody: replaced when a member arrived or left
            $table->timestamp('created_at');
            $table->index(['household_id', 'starts_on']);
        });
        DB::statement("alter table split_keys add constraint split_keys_reason_is_known check (reason in ('defined', 'member_joined', 'member_left'))");
        DB::statement("alter table split_keys add constraint split_keys_defined_by_a_person check ((reason = 'defined') = (created_by is not null))");
        DB::statement('alter table split_keys add constraint split_keys_replacer_replaced check (replaced_by is null or replaced_at is not null)');
        DB::statement('create unique index split_keys_one_stands_for_a_day on split_keys (household_id, starts_on) where replaced_at is null');

        // The share of each member a key lists, zero included. Their sum is exactly a whole: checked where a
        // key is written (App\Households\Split), in the same database transaction.
        Schema::create('split_key_shares', function (Blueprint $table) {
            $table->foreignUuid('split_key_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->integer('share');
            $table->primary(['split_key_id', 'user_id']);
        });
        DB::statement('alter table split_key_shares add constraint split_key_shares_within_a_whole check (share >= 0 and share <= '.self::WHOLE.')');

        // The split a person gave one line, in place of the key of its day: one stands for a line at most.
        // Taken back, or replaced by another one, it stays in the history with who did it and when.
        Schema::create('transaction_splits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('transaction_id')->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('removed_at')->nullable();
            $table->foreignId('removed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->index('transaction_id');
        });
        DB::statement('alter table transaction_splits add constraint transaction_splits_removed_by_a_person check ((removed_at is null) = (removed_by is null))');
        DB::statement('create unique index transaction_splits_one_stands_for_a_line on transaction_splits (transaction_id) where removed_at is null');

        Schema::create('transaction_split_shares', function (Blueprint $table) {
            $table->foreignUuid('transaction_split_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->integer('share');
            $table->primary(['transaction_split_id', 'user_id']);
        });
        DB::statement('alter table transaction_split_shares add constraint transaction_split_shares_within_a_whole check (share >= 0 and share <= '.self::WHOLE.')');
    }

    public function down(): void
    {
        Schema::dropIfExists('transaction_split_shares');
        Schema::dropIfExists('transaction_splits');
        Schema::dropIfExists('split_key_shares');
        Schema::dropIfExists('split_keys');
    }
};
