<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LOT-07: what is left to repay of a loan, as its lender said it on a given day (AD-024, B).
 *
 * Incremental (AD-014): one new table, nothing that exists is changed. An observation is an amount
 * a person read in a document of the lender and entered with its day — the principal owed at the
 * end of that day. It is no line of the register and makes none; it enters no total. Amounts are
 * integer cents.
 */
return new class extends Migration
{
    /** No amount of a loan goes beyond 100 000 000 000,00 (App\Models\Loan::MAX_CENTS). */
    private const MOST = 10_000_000_000_000;

    public function up(): void
    {
        // One observation for a loan and a day: several days may be observed, each once. Its day is today at
        // the latest and never before the loan was taken: that is checked where it is written (App\Models\Loan),
        // on the day the application reads, as every rule about a day to come is (AD-023).
        Schema::create('loan_observations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('loan_id')->constrained()->cascadeOnDelete();
            $table->date('observed_on');
            $table->bigInteger('principal_cents');              // what was left to repay at the end of that day; 0: repaid
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['loan_id', 'observed_on']);
        });
        DB::statement('alter table loan_observations add constraint loan_observations_principal_is_owed check (principal_cents >= 0 and principal_cents <= '.self::MOST.')');
    }

    public function down(): void
    {
        Schema::dropIfExists('loan_observations');
    }
};
