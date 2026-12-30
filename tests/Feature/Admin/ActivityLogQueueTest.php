<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Services\ActivityLogService;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Modules\Admin\Jobs\RecordActivityLogJob;
use Modules\Admin\Models\ActivityLog;
use Modules\Admin\Services\ActivityLogService as AdminActivityLogService;
use RuntimeException;
use Tests\TestCase;

class ActivityLogQueueTest extends TestCase
{
    use RefreshDatabase;

    public function test_logging_queues_a_job_with_the_actor_captured_at_dispatch(): void
    {
        Queue::fake();
        $user = User::factory()->create(['name' => 'Dr. Ahmed']);
        $this->actingAs($user);

        app(ActivityLogService::class)->log('created', 'booking', 'B-1', 'new booking', null, ['status' => 'waiting']);

        Queue::assertPushed(RecordActivityLogJob::class, function (RecordActivityLogJob $job) use ($user) {
            return $job->entry['user_id'] === $user->id
                && $job->entry['user_name'] === 'Dr. Ahmed'
                && $job->entry['module'] === 'booking'
                && $job->entry['record_id'] === 'B-1'
                && $job->entry['old_values'] === null
                && $job->entry['new_values'] === ['status' => 'waiting']
                && $job->afterCommit === true;
        });
        $this->assertSame(0, ActivityLog::count());
    }

    public function test_admin_module_service_also_queues_and_maps_empty_values_to_null(): void
    {
        Queue::fake();

        app(AdminActivityLogService::class)->log('updated', 'doctor', '7', 'edit');

        Queue::assertPushed(RecordActivityLogJob::class, fn (RecordActivityLogJob $job) => $job->entry['old_values'] === null
            && $job->entry['new_values'] === null
            && $job->entry['user_id'] === null);
    }

    public function test_job_writes_the_entry_with_its_captured_time(): void
    {
        $this->travelTo('2026-12-01 10:00:00');
        $job = RecordActivityLogJob::forCurrentRequest('deleted', 'clinic', 'C-9', 'removed', ['a' => 1], null);
        $this->travelTo('2026-12-01 10:05:00');

        $job->handle();

        $log = ActivityLog::sole();
        $this->assertSame('clinic', $log->module);
        $this->assertSame(['a' => 1], $log->old_values);
        $this->assertNull($log->new_values);
        $this->assertSame('2026-12-01 10:00:00', $log->created_at->toDateTimeString());
    }

    public function test_entry_is_written_once_the_transaction_commits(): void
    {
        DB::transaction(fn () => app(ActivityLogService::class)->log('created', 'booking', 'B-2'));

        $this->assertTrue(ActivityLog::where('record_id', 'B-2')->exists());
    }

    public function test_no_entry_is_written_when_the_transaction_rolls_back(): void
    {
        try {
            DB::transaction(function () {
                app(ActivityLogService::class)->log('created', 'booking', 'B-3');

                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
        }

        $this->assertFalse(ActivityLog::where('record_id', 'B-3')->exists());
    }

    public function test_model_uses_the_configured_log_connection(): void
    {
        config(['activity-log.connection' => 'logs']);

        $this->assertSame('logs', (new ActivityLog)->getConnectionName());
    }

    public function test_listing_uses_the_user_name_snapshot(): void
    {
        $user = User::factory()->create(['name' => 'Renamed Later']);
        (new ActivityLog)->forceFill([
            'user_id' => $user->id, 'user_name' => 'Original Name', 'action' => 'created',
            'module' => 'booking', 'description' => 'x', 'created_at' => now(),
        ])->save();

        $logs = app(ActivityLogService::class)->list(['module' => 'booking']);

        $this->assertSame('Original Name', $logs->items()[0]->user_name);
    }

    public function test_prune_removes_only_entries_past_retention(): void
    {
        config(['activity-log.retention_days' => 30]);
        foreach (['old' => now()->subDays(31), 'recent' => now()->subDays(29)] as $recordId => $createdAt) {
            (new ActivityLog)->forceFill([
                'action' => 'created', 'module' => 'booking', 'record_id' => $recordId, 'created_at' => $createdAt,
            ])->save();
        }

        $this->artisan('model:prune', ['--model' => [ActivityLog::class]])->assertSuccessful();

        $this->assertSame(['recent'], ActivityLog::pluck('record_id')->all());
    }

    public function test_cleanup_of_activity_log_and_telescope_is_scheduled_daily(): void
    {
        $commands = collect(app(Schedule::class)->events())
            ->map(fn (Event $event) => [$event->command, $event->expression]);

        $this->assertTrue($commands->contains(fn ($c) => str_contains($c[0], 'model:prune')
            && str_contains($c[0], 'ActivityLog') && $c[1] === '0 3 * * *'));
        $this->assertTrue($commands->contains(fn ($c) => str_contains($c[0], 'telescope:prune')
            && str_contains($c[0], '--hours=48') && $c[1] === '15 3 * * *'));
    }
}
