<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Moves activity_logs (with its rows) and the Telescope tables (debug data,
 * not copied) from the main database to their own connection — the "logs"
 * SQLite file by default. A no-op when that connection is the default one
 * (tests) or the tables were already created there on a fresh install.
 */
return new class extends Migration
{
    private const TELESCOPE_TABLES = ['telescope_entries_tags', 'telescope_entries', 'telescope_monitoring'];

    public function up(): void
    {
        $this->moveActivityLogs();
        $this->moveTelescope();
    }

    public function down(): void
    {
        // Rows stay in the logs database; down only restores empty tables on
        // the main connection so the previous code can run again.
        $main = DB::getDefaultConnection();

        if (config('activity-log.connection') !== $main && ! Schema::hasTable('activity_logs')) {
            config(['activity-log.connection' => $main]);
            $this->createActivityLogsTable();
        }

        if (config('telescope.storage.database.connection') !== $main && ! Schema::hasTable('telescope_entries')) {
            config(['telescope.storage.database.connection' => $main]);
            $this->createTelescopeTables();
        }
    }

    private function moveActivityLogs(): void
    {
        $main = DB::getDefaultConnection();
        $target = config('activity-log.connection');

        // A stale config cache yields null, which resolves to the main
        // connection: copying would be onto itself and then drop the table.
        if (! $target || $target === $main) {
            return;
        }

        if (! Schema::connection($target)->hasTable('activity_logs')) {
            $this->createActivityLogsTable();
        }

        if (! Schema::hasTable('activity_logs')) {
            return;
        }

        $source = DB::table('activity_logs');
        $logs = DB::connection($target);

        $source->clone()->orderBy('id')->chunkById(500, function ($rows) use ($logs) {
            $logs->table('activity_logs')->insertOrIgnore($rows->map(fn ($row) => (array) $row)->all());
        });

        $missing = $source->clone()->count() - $logs->table('activity_logs')->count();

        if ($missing > 0) {
            throw new RuntimeException("activity_logs copy incomplete ({$missing} rows missing); main table left in place.");
        }

        Schema::drop('activity_logs');
    }

    private function moveTelescope(): void
    {
        $main = DB::getDefaultConnection();
        $target = config('telescope.storage.database.connection');

        if ($target === $main) {
            return;
        }

        if (! Schema::connection($target)->hasTable('telescope_entries')) {
            $this->createTelescopeTables();
        }

        foreach (self::TELESCOPE_TABLES as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function createActivityLogsTable(): void
    {
        (require database_path('migrations/2026_04_14_200006_create_activity_logs_table.php'))->up();
    }

    private function createTelescopeTables(): void
    {
        (require database_path('migrations/2026_04_14_151832_create_telescope_entries_table.php'))->up();
    }
};
