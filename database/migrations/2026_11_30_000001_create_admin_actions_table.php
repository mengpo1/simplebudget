<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Journal of the sensitive administrative actions (docs/SECURITY.md): who did what to whom, and when.
 * It holds no secret and no amount, and the application can only add rows to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_actions', function (Blueprint $table) {
            $table->id();
            // Null: the action was run from the server command line, not by a signed-in administrator.
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('subject_id')->constrained('users')->restrictOnDelete();
            $table->string('action');
            $table->text('details')->nullable();
            $table->timestamp('created_at');
            $table->index(['subject_id', 'created_at']);
        });

        // Append-only for every query of the application, whatever code issues it.
        // (OR REPLACE: rebuilding the schema drops the tables, not the functions.)
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION admin_actions_are_append_only() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'admin_actions is append-only';
            END;
            $$;
            CREATE TRIGGER admin_actions_no_change BEFORE UPDATE OR DELETE ON admin_actions
                FOR EACH ROW EXECUTE FUNCTION admin_actions_are_append_only();
            CREATE TRIGGER admin_actions_no_truncate BEFORE TRUNCATE ON admin_actions
                FOR EACH STATEMENT EXECUTE FUNCTION admin_actions_are_append_only();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_actions');
        DB::unprepared('DROP FUNCTION IF EXISTS admin_actions_are_append_only()');
    }
};
