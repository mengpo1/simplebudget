<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LOT-06: loans and their repayment schedules (REQ-20, AD-022).
 *
 * Incremental (AD-014): two new tables, nothing that exists is changed. No line of the register is
 * written, moved or re-dated: an instalment is a line of a schedule, never a line of the register,
 * and paying one is a relation with a line that is already there. Amounts are integer cents; a rate
 * is a whole number of thousandths of a percent a year (3,45 % = 3450).
 */
return new class extends Migration
{
    /** No amount of a loan goes beyond 100 000 000 000,00: sums of a whole schedule stay whole numbers. */
    private const MOST = 10_000_000_000_000;

    public function up(): void
    {
        // A loan: its terms as a person entered them, and who decided what. It belongs to the account its
        // instalments are paid from: who sees the account sees it.
        Schema::create('loans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('account_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('lender')->nullable();
            $table->bigInteger('principal_cents');
            $table->date('started_on');
            $table->integer('rate_milli_percent');              // nominal rate a year, in thousandths of a percent
            $table->smallInteger('instalments');                // how many instalments the loan was taken for
            $table->string('frequency');                        // monthly, quarterly, half_yearly or yearly
            $table->bigInteger('payment_cents');                // one instalment, principal and interest, without insurance
            $table->boolean('payment_given');                   // true: the figure of the lender, typed in; false: worked out
            $table->bigInteger('insurance_cents');              // for each instalment
            $table->bigInteger('fees_cents');                   // arrangement fees, paid once: no part of the schedule
            $table->date('first_due_on');
            $table->date('followed_from')->nullable();          // instalments due before this day are deemed paid, before the follow-up
            $table->date('ended_on')->nullable();               // over, as a person said
            $table->jsonb('history');                           // who decided what, and when
            $table->timestamps();
            $table->index('account_id');
        });
        DB::statement('alter table loans add constraint loans_principal_is_borrowed check (principal_cents > 0 and principal_cents <= '.self::MOST.')');
        DB::statement('alter table loans add constraint loans_rate_is_a_rate check (rate_milli_percent >= 0 and rate_milli_percent <= 100000)');
        DB::statement('alter table loans add constraint loans_instalments_are_counted check (instalments >= 1 and instalments <= 600)');
        DB::statement("alter table loans add constraint loans_frequency_is_known check (frequency in ('monthly', 'quarterly', 'half_yearly', 'yearly'))");
        // An instalment is at most what repays everything at once: the principal and a year of interest at 100 %.
        DB::statement('alter table loans add constraint loans_payment_is_paid check (payment_cents > 0 and payment_cents <= '.(2 * self::MOST).')');
        DB::statement('alter table loans add constraint loans_insurance_is_no_income check (insurance_cents >= 0 and insurance_cents <= '.self::MOST.')');
        DB::statement('alter table loans add constraint loans_fees_are_no_income check (fees_cents >= 0 and fees_cents <= '.self::MOST.')');

        // One instalment of a schedule: what part of it repays the principal, what part is interest, insurance
        // or fees, and what is left to repay after it. Worked out, read from a file of the lender or entered
        // by hand; due on any day, to come as well (AD-022). Paid by one line of the register at most — and a
        // line pays one instalment.
        Schema::create('loan_instalments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('loan_id')->constrained()->cascadeOnDelete();
            $table->smallInteger('number');
            $table->date('due_on');
            $table->bigInteger('principal_cents');
            $table->bigInteger('interest_cents');
            $table->bigInteger('insurance_cents');
            $table->bigInteger('fees_cents');
            $table->bigInteger('balance_after_cents');
            $table->string('source');                           // computed, imported or manual
            $table->foreignUuid('transaction_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('matched_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('matched_at')->nullable();
            $table->timestamps();
            $table->unique(['loan_id', 'number']);
        });
        DB::statement('alter table loan_instalments add constraint loan_instalments_number_is_a_rank check (number >= 1)');
        DB::statement('alter table loan_instalments add constraint loan_instalments_parts_are_paid check ('
            .'principal_cents >= 0 and principal_cents <= '.self::MOST.' and interest_cents >= 0 and interest_cents <= '.self::MOST
            .' and insurance_cents >= 0 and insurance_cents <= '.self::MOST.' and fees_cents >= 0 and fees_cents <= '.self::MOST.')');
        DB::statement('alter table loan_instalments add constraint loan_instalments_balance_is_no_credit check (balance_after_cents >= 0 and balance_after_cents <= '.self::MOST.')');
        DB::statement("alter table loan_instalments add constraint loan_instalments_source_is_known check (source in ('computed', 'imported', 'manual'))");
        DB::statement('alter table loan_instalments add constraint loan_instalments_payment_has_an_author check ('
            .'(transaction_id is null) = (matched_by is null) and (transaction_id is null) = (matched_at is null))');
    }

    public function down(): void
    {
        Schema::dropIfExists('loan_instalments');
        Schema::dropIfExists('loans');
    }
};
