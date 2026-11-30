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
            // When the person concerned was first shown the line: the in-application alert runs from then.
            $table->timestamp('first_shown_at')->nullable();
            $table->index(['subject_id', 'created_at']);
        });

        // Append-only: a line enters not yet shown, and every UPDATE, DELETE and TRUNCATE is refused,
        // with one exception: noting once, after the action, when the line was first shown.
        // (OR REPLACE: rebuilding the schema drops tables, not functions.)
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION admin_actions_are_append_only() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.first_shown_at IS NULL THEN
                        RETURN NEW;
                    END IF;
                ELSIF TG_OP = 'UPDATE' THEN
                    IF OLD.first_shown_at IS NULL AND NEW.first_shown_at >= OLD.created_at
                        AND (NEW.id, NEW.actor_id, NEW.subject_id, NEW.action, NEW.details, NEW.created_at)
                            IS NOT DISTINCT FROM (OLD.id, OLD.actor_id, OLD.subject_id, OLD.action, OLD.details, OLD.created_at) THEN
                        RETURN NEW;
                    END IF;
                END IF;
                RAISE EXCEPTION 'admin_actions is append-only';
            END;
            $$;
            CREATE TRIGGER admin_actions_no_change BEFORE INSERT OR UPDATE OR DELETE ON admin_actions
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
