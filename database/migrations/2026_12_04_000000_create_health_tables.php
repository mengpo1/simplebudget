<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LOT-06: health refunds set against medical expenses, and what a person says of their follow-up
 * (REQ-19, AD-022).
 *
 * Incremental (AD-014): two new tables, nothing that exists is changed. No line of the register is
 * written, moved or re-dated: a refund set against an expense is a relation between two lines that
 * are already there. Nothing medical is stored: no diagnosis, no document, no social security number.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The part of a refund received that covers a medical expense. Undone, it is marked, never
        // erased: the history stays.
        Schema::create('reimbursements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('expense_id')->constrained('transactions')->restrictOnDelete();
            $table->foreignUuid('refund_id')->constrained('transactions')->restrictOnDelete();
            $table->bigInteger('amount_cents');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('undone_at')->nullable();
            $table->foreignId('undone_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index('refund_id');
        });
        DB::statement('alter table reimbursements add constraint reimbursements_amount_is_positive check (amount_cents > 0)');
        DB::statement('alter table reimbursements add constraint reimbursements_link_two_lines check (expense_id <> refund_id)');
        DB::statement('alter table reimbursements add constraint reimbursements_undoing_has_an_author check ((undone_at is null) = (undone_by is null))');
        // One relation at most between an expense and a refund, among those that hold: its amount is corrected, never doubled.
        DB::statement('create unique index reimbursements_one_per_pair on reimbursements (expense_id, refund_id) where undone_at is null');

        // What a person says of one line: who paid a refund back; what is still expected for an
        // expense — a note, never a line —, and whether its follow-up is over.
        Schema::create('health_followups', function (Blueprint $table) {
            $table->foreignUuid('transaction_id')->primary()->constrained()->restrictOnDelete();
            $table->string('payer')->nullable();                // health_insurance, mutual or other: of a refund received
            $table->bigInteger('expected_cents')->nullable();   // of an expense: what a person still expects back, if they said so
            $table->timestamp('closed_at')->nullable();         // of an expense: nothing more is expected
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
        DB::statement("alter table health_followups add constraint health_followups_payer_is_known check (payer in ('health_insurance', 'mutual', 'other'))");
        DB::statement('alter table health_followups add constraint health_followups_expected_is_no_debt check (expected_cents is null or expected_cents >= 0)');
        DB::statement('alter table health_followups add constraint health_followups_closing_has_an_author check ((closed_at is null) = (closed_by is null))');
    }

    public function down(): void
    {
        Schema::dropIfExists('health_followups');
        Schema::dropIfExists('reimbursements');
    }
};
