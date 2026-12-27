<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table transactions drop constraint transactions_category_source_is_known');
        DB::statement("alter table transactions add constraint transactions_category_source_is_known check (category_source in ('manual', 'manual_isolated', 'learned', 'dictionary'))");
    }

    public function down(): void
    {
        // The previous application cannot represent a non-teaching manual choice.
        // Refuse rather than making those choices teach silently on rollback.
        if (DB::table('transactions')->where('category_source', 'manual_isolated')->exists()
            || DB::table('transaction_versions')->where('category_source', 'manual_isolated')->exists()) {
            throw new \RuntimeException('Restore a backup before rolling back isolated category choices.');
        }
        DB::statement('alter table transactions drop constraint transactions_category_source_is_known');
        DB::statement("alter table transactions add constraint transactions_category_source_is_known check (category_source in ('manual', 'learned', 'dictionary'))");
    }
};
