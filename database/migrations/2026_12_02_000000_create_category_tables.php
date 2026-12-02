<?php

use App\Categories\LabelKey;
use App\Models\Category;
use App\Models\Household;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LOT-04: categories, the category of each line and where it came from, the lines marked as
 * fixed charges, and the accounts counted as available cash (docs/FINANCE.md R-17 to R-20).
 *
 * Incremental (AD-014): nothing that exists is changed or removed. Existing lines receive their
 * label key and stay uncategorised; existing households and people receive the initial categories.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Common to a household, or private to one person: one of the two, never both (R-17).
            $table->foreignId('household_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->uuid('parent_id')->nullable();   // a sub-category has a parent; two levels at most
            $table->string('kind');                 // expense or income
            $table->string('name');
            $table->string('code')->nullable();     // the entry of the initial nomenclature it comes from, if any
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->index(['household_id', 'kind']);
            $table->index(['user_id', 'kind']);
        });
        // Once the table has its key: a category refers to another one of the same table.
        Schema::table('categories', fn (Blueprint $table) => $table->foreign('parent_id')->references('id')->on('categories')->restrictOnDelete());
        DB::statement('alter table categories add constraint categories_have_one_owner check ((household_id is null) <> (user_id is null))');
        DB::statement("alter table categories add constraint categories_kind_is_known check (kind in ('expense', 'income'))");

        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignUuid('category_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('category_source')->nullable();   // manual, learned or dictionary; null without category
            // What is left of the original label once payment words, dates and numbers are gone (R-18).
            $table->string('label_key')->default('');
            $table->boolean('fixed_charge')->default(false);  // marked by hand, line by line (R-20)
            $table->index('label_key');
            $table->index('category_id');
        });
        DB::statement("alter table transactions add constraint transactions_category_source_is_known check (category_source in ('manual', 'learned', 'dictionary'))");
        DB::statement('alter table transactions add constraint transactions_category_has_a_source check ((category_id is null) = (category_source is null))');

        Schema::table('transaction_versions', function (Blueprint $table) {
            $table->foreignUuid('category_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('category_source')->nullable();
            $table->boolean('fixed_charge')->default(false);
        });

        Schema::table('accounts', function (Blueprint $table) {
            // Whether its balance counts as available cash: chosen by its owner (R-20).
            $table->boolean('available')->default(true);
        });
        DB::table('accounts')->where('type', 'savings')->update(['available' => false]);

        // The label key of the lines that exist: from the label the bank gave when the line was
        // created by an import, from its first label otherwise.
        DB::table('transactions')->orderBy('id')->select('id')->chunk(1000, function ($lines) {
            $first = DB::table('transaction_versions')->whereIn('transaction_id', $lines->pluck('id'))
                ->where('action', 'created')->pluck('label', 'transaction_id');
            foreach ($first as $id => $label) {
                DB::table('transactions')->where('id', $id)->update(['label_key' => LabelKey::of((string) $label)]);
            }
        });

        Household::query()->get()->each(fn (Household $household) => Category::seedFor($household));
        User::query()->whereNull('household_id')->get()->each(fn (User $user) => Category::seedFor($user));
    }

    public function down(): void
    {
        Schema::table('accounts', fn (Blueprint $table) => $table->dropColumn('available'));
        Schema::table('transaction_versions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('category_id');
            $table->dropColumn(['category_source', 'fixed_charge']);
        });
        DB::statement('alter table transactions drop constraint transactions_category_has_a_source');
        DB::statement('alter table transactions drop constraint transactions_category_source_is_known');
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('category_id');
            $table->dropIndex(['label_key']);
            $table->dropColumn(['category_source', 'label_key', 'fixed_charge']);
        });
        Schema::dropIfExists('categories');
    }
};
