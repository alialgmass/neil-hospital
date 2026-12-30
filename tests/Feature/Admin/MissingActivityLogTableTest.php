<?php

namespace Tests\Feature\Admin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Modules\Admin\Actions\WipeBookingsAction;
use Tests\TestCase;

class MissingActivityLogTableTest extends TestCase
{
    use RefreshDatabase;

    public function test_wipe_succeeds_without_the_activity_logs_table(): void
    {
        Schema::drop('activity_logs');

        $this->assertSame(0, app(WipeBookingsAction::class)->execute());
    }

    public function test_move_migration_keeps_the_table_when_the_config_cache_is_stale(): void
    {
        config(['activity-log.connection' => null]);

        (require database_path('migrations/2026_12_17_055008_move_activity_logs_and_telescope_to_logs_connection.php'))->up();

        $this->assertTrue(Schema::hasTable('activity_logs'));
    }

    public function test_restore_migration_recreates_a_missing_table(): void
    {
        Schema::drop('activity_logs');

        (require database_path('migrations/2026_12_23_000000_restore_missing_activity_logs_table.php'))->up();

        $this->assertTrue(Schema::hasTable('activity_logs'));
    }
}
