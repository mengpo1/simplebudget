<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LOT-07: what is owned beside the bank accounts, valued by hand, with the history of its values
 * (DF-018, DF-030, AD-024).
 *
 * Incremental (AD-014): two new tables, nothing that exists is changed. A valuation is an amount a
 * person entered with its day: it is no line of the register and makes none, and it enters no total.
 * No snapshot of any wealth is stored anywhere: the wealth of a day is worked out again, each time,
 * from the register, these valuations and the loans. Amounts are integer cents.
 */
return new class extends Migration
{
    /** No value goes beyond 100 000 000 000,00 (App\Models\Asset::MAX_CENTS). */
    private const MOST = 10_000_000_000_000;

    public function up(): void
    {
        // An asset: private to one person or common to a household — one of the two, never both, chosen at
        // creation —, part of the wealth from the day it is followed until the day before it was archived.
        Schema::create('assets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('household_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('type');                             // investment, life_insurance, securities, real_estate or other
            $table->date('followed_from');                      // before this day it is no part of the wealth
            $table->date('ended_on')->nullable();               // archived: no part of the wealth from this day on
            $table->jsonb('history');                           // who decided what, and when, with the value before and after
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index('user_id');
            $table->index('household_id');
        });
        DB::statement('alter table assets add constraint assets_have_one_owner check ((household_id is null) <> (user_id is null))');
        DB::statement("alter table assets add constraint assets_type_is_known check (type in ('investment', 'life_insurance', 'securities', 'real_estate', 'other'))");
        DB::statement('alter table assets add constraint assets_end_after_they_start check (ended_on is null or ended_on >= followed_from)');

        // What an asset was worth at the end of a day, as a person said it: one valuation for an asset and a
        // day. Its day is today at the latest and never before the asset is followed: that is checked where
        // it is written (App\Models\Asset), on the day the application reads, as every rule about a day to come is.
        Schema::create('asset_valuations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('asset_id')->constrained()->cascadeOnDelete();
            $table->date('valued_on');
            $table->bigInteger('value_cents');                  // 0 is a value: worth nothing, which is not "unknown"
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['asset_id', 'valued_on']);
        });
        DB::statement('alter table asset_valuations add constraint asset_valuations_value_is_owned check (value_cents >= 0 and value_cents <= '.self::MOST.')');
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_valuations');
        Schema::dropIfExists('assets');
    }
};
