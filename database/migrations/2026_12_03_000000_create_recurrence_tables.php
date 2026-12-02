<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LOT-05: recurring expenses (fixed charges, subscriptions), alerts, and the expenses marked as
 * exceptional (docs/FINANCE.md R-22 to R-27).
 *
 * Incremental (AD-014): nothing that exists is removed. One meaning is made explicit: the mark of
 * fixed charge of a line becomes a decision with three states — said to be one, said not to be one,
 * or nothing said, in which case the line follows the recurring expense it belongs to. Lines marked
 * by hand keep their mark; the others, which only held the default, hold "nothing said".
 */
return new class extends Migration
{
    public function up(): void
    {
        // A recurring expense: the payments of one label on one account (R-22). Its payments are
        // not listed here: they are read in the register, so nothing has to be kept in step with it.
        Schema::create('recurrences', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('account_id')->constrained()->restrictOnDelete();
            $table->string('label_key');
            // Only the payments of about this amount, when one label carries several things; null for all of them.
            $table->bigInteger('amount_cents')->nullable();
            $table->string('name');
            $table->string('frequency');                        // weekly, monthly, quarterly, half_yearly or yearly
            $table->string('state');                            // proposed, confirmed, rejected or stopped
            $table->boolean('fixed_charge')->default(false);    // a regular charge for its readers: counts in what is left after fixed charges
            $table->boolean('subscription')->default(false);    // a service one subscribed to
            $table->string('origin');                           // detected or manual
            $table->date('stopped_on')->nullable();             // the last day whose payments belong to it, once it is no longer followed
            $table->jsonb('history');                           // who decided what, and when
            $table->timestamps();
            $table->index(['account_id', 'label_key']);
        });
        DB::statement("alter table recurrences add constraint recurrences_frequency_is_known check (frequency in ('weekly', 'monthly', 'quarterly', 'half_yearly', 'yearly'))");
        DB::statement("alter table recurrences add constraint recurrences_state_is_known check (state in ('proposed', 'confirmed', 'rejected', 'stopped'))");
        DB::statement("alter table recurrences add constraint recurrences_origin_is_known check (origin in ('detected', 'manual'))");
        DB::statement("alter table recurrences add constraint recurrences_stopped_has_a_day check ((state = 'stopped') = (stopped_on is not null))");
        DB::statement('alter table recurrences add constraint recurrences_amount_is_a_payment check (amount_cents is null or amount_cents < 0)');
        // One per label and account, or one per exact amount of that label. That a label is not followed
        // whole and amount by amount at once is the rule of the model (Recurrence::refuseToShare).
        DB::statement('create unique index recurrences_one_per_label on recurrences (account_id, label_key) where amount_cents is null');
        DB::statement('create unique index recurrences_one_per_amount on recurrences (account_id, label_key, amount_cents) where amount_cents is not null');

        // An alert: something found on one account, to be checked by a person who sees it (R-26, DF-023).
        Schema::create('alerts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('account_id')->constrained()->restrictOnDelete();
            $table->string('type');                             // recurrence, subscription, price_increase, unusual_payment or category_increase
            $table->string('fingerprint')->unique();            // what it is about: the same fact never makes two alerts
            // A proposal that is withdrawn takes no answered alert with it: the alert only loses its link.
            $table->foreignUuid('recurrence_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('transaction_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('category_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('occurred_on');
            $table->bigInteger('amount_cents');
            $table->jsonb('details');                           // the figures it was compared with
            $table->string('state');                            // open, confirmed, rejected or handled
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['account_id', 'state']);
        });
        DB::statement("alter table alerts add constraint alerts_type_is_known check (type in ('recurrence', 'subscription', 'price_increase', 'unusual_payment', 'category_increase'))");
        DB::statement("alter table alerts add constraint alerts_state_is_known check (state in ('open', 'confirmed', 'rejected', 'handled'))");
        DB::statement("alter table alerts add constraint alerts_decision_has_an_author check ((state = 'open') = (decided_at is null))");

        Schema::table('transactions', function (Blueprint $table) {
            $table->boolean('exceptional')->default(false);     // said by a person not to be an ordinary expense (R-25)
        });
        Schema::table('transaction_versions', function (Blueprint $table) {
            $table->boolean('exceptional')->default(false);
        });
        // Three states for the mark of fixed charge: true and false are decisions made by hand, null is none.
        foreach (['transactions', 'transaction_versions'] as $table) {
            DB::statement("alter table {$table} alter column fixed_charge drop default");
            DB::statement("alter table {$table} alter column fixed_charge drop not null");
            DB::table($table)->where('fixed_charge', false)->update(['fixed_charge' => null]);
        }

        Schema::table('accounts', function (Blueprint $table) {
            // The day its recurring expenses and alerts were last worked out; nothing once its lines changed
            // since: to be done again before they are shown (R-27).
            $table->date('detected_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('accounts', fn (Blueprint $table) => $table->dropColumn('detected_on'));
        foreach (['transactions', 'transaction_versions'] as $table) {
            DB::table($table)->whereNull('fixed_charge')->update(['fixed_charge' => false]);
            DB::statement("alter table {$table} alter column fixed_charge set default false");
            DB::statement("alter table {$table} alter column fixed_charge set not null");
        }
        Schema::table('transaction_versions', fn (Blueprint $table) => $table->dropColumn('exceptional'));
        Schema::table('transactions', fn (Blueprint $table) => $table->dropColumn('exceptional'));
        Schema::dropIfExists('alerts');
        Schema::dropIfExists('recurrences');
    }
};
