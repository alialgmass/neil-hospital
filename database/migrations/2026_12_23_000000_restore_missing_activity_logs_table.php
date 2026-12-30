<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * Recreates activity_logs where the move to the logs connection left a server
 * without it (e.g. migrated with a stale config cache).
 */
return new class extends Migration
{
    public function up(): void
    {
        $connection = config('activity-log.connection');
        $database = config("database.connections.{$connection}");

        if (($database['driver'] ?? null) === 'sqlite'
            && $database['database'] !== ':memory:'
            && ! File::exists($database['database'])) {
            File::put($database['database'], '');
        }

        if (! Schema::connection($connection)->hasTable('activity_logs')) {
            (require database_path('migrations/2026_04_14_200006_create_activity_logs_table.php'))->up();
        }
    }

    public function down(): void {}
};
