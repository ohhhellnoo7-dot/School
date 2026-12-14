<?php

use App\Services\UndoTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['pgsql', 'sqlite'])) {
            return;
        }
        Schema::create('school_undo_buffer', function (Blueprint $t) {
            $t->id();
            $t->bigInteger('batch')->index();
            $t->string('entity');
            $t->longText('prior')->nullable();
            $t->longText('saved')->nullable();
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
CREATE FUNCTION school_capture_change() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    batch_id text := current_setting('school.undo_batch', true);
BEGIN
    IF coalesce(batch_id, '') <> '' THEN
        INSERT INTO school_undo_buffer(batch,entity,prior,saved)
        VALUES (batch_id::bigint, TG_TABLE_NAME,
            CASE WHEN TG_OP <> 'INSERT' AND TG_ARGV[0] = 'edit' THEN row_to_json(OLD)::text END,
            CASE WHEN TG_OP <> 'DELETE' AND TG_ARGV[0] = 'edit' THEN row_to_json(NEW)::text END);
    END IF;
    RETURN NULL;
END;
$$
SQL);
        } else {
            Schema::create('school_undo_context', fn (Blueprint $t) => $t->bigInteger('batch'));
        }
        foreach (array_merge(UndoTables::EDITABLE, UndoTables::BLOCKED) as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $mode = in_array($table, UndoTables::EDITABLE) ? 'edit' : 'block';
            if (DB::getDriverName() === 'pgsql') {
                DB::unprepared("CREATE TRIGGER school_capture AFTER INSERT OR UPDATE OR DELETE ON $table FOR EACH ROW EXECUTE FUNCTION school_capture_change('$mode')");

                continue;
            }
            $columns = Schema::getColumnListing($table);
            $row = fn ($alias) => $mode === 'block' ? 'NULL' : 'json_object('.implode(',', array_map(fn ($c) => "'$c', $alias.\"$c\"", $columns)).')';
            foreach (['INSERT', 'UPDATE', 'DELETE'] as $event) {
                $old = $event === 'INSERT' ? 'NULL' : $row('OLD');
                $new = $event === 'DELETE' ? 'NULL' : $row('NEW');
                DB::unprepared("CREATE TRIGGER school_capture_{$table}_{$event} AFTER $event ON $table
                    WHEN EXISTS (SELECT 1 FROM school_undo_context)
                    BEGIN INSERT INTO school_undo_buffer(batch,entity,prior,saved)
                    SELECT batch,'$table',$old,$new FROM school_undo_context; END");
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS school_capture_change() CASCADE');
        } elseif (DB::getDriverName() === 'sqlite') {
            foreach (array_merge(UndoTables::EDITABLE, UndoTables::BLOCKED) as $table) {
                foreach (['INSERT', 'UPDATE', 'DELETE'] as $event) {
                    DB::unprepared("DROP TRIGGER IF EXISTS school_capture_{$table}_{$event}");
                }
            }
            Schema::dropIfExists('school_undo_context');
        }
        Schema::dropIfExists('school_undo_buffer');
    }
};
