<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Database-level protection for the restriction history: any UPDATE or
 * DELETE statement on visitor_restriction_actions is rejected, whether it
 * comes from the app, tinker or a SQL client.
 *
 * Deleting a visitor (or a flag) still removes their history through the
 * foreign-key cascade: InnoDB does not fire triggers for cascaded
 * foreign-key actions, so the purge command keeps working.
 *
 * MySQL / MariaDB only. A non-administrator account can create these
 * triggers when log_bin_trust_function_creators is ON (checked on Azure,
 * 2026-12-02). Kept apart from the table migration so a failure here can
 * never leave the history table half-created. SQLite (the test database)
 * relies on the model guard (App\Models\VisitorRestrictionAction).
 */
return new class extends Migration
{
    private const NO_UPDATE = 'visitor_restriction_actions_no_update';

    private const NO_DELETE = 'visitor_restriction_actions_no_delete';

    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS '.self::NO_UPDATE);
        DB::unprepared('DROP TRIGGER IF EXISTS '.self::NO_DELETE);
        DB::unprepared('CREATE TRIGGER '.self::NO_UPDATE.' BEFORE UPDATE ON visitor_restriction_actions FOR EACH ROW '
            ."SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'visitor_restriction_actions is append-only: rows cannot be updated.'");
        DB::unprepared('CREATE TRIGGER '.self::NO_DELETE.' BEFORE DELETE ON visitor_restriction_actions FOR EACH ROW '
            ."SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'visitor_restriction_actions is append-only: rows cannot be deleted.'");
    }

    public function down(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS '.self::NO_UPDATE);
        DB::unprepared('DROP TRIGGER IF EXISTS '.self::NO_DELETE);
    }
};
