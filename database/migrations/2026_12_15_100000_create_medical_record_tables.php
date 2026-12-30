<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Inpatient medical file (spec 008): episodes, form instances, independently
 * signed sections, an append-only signature trail, and file custody tracking.
 *
 * Every table is forced to InnoDB — some production tables are MyISAM, and
 * signing relies on transactions, row locks and foreign keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('medical_record_episodes', function (Blueprint $table) {
            $table->engine('InnoDB');
            $table->ulid('id')->primary();
            $table->foreignUlid('booking_id')->unique('mr_episodes_booking_unique');
            $table->string('file_no', 20)->index('mr_episodes_file_no_idx');
            $table->string('dept', 20);
            $table->dateTime('admitted_at');
            $table->dateTime('discharged_at')->nullable();
            $table->string('status', 20)->default('open');
            $table->text('close_reason')->nullable();
            $table->foreignId('created_by')->nullable()->index('mr_episodes_created_by_fk');
            $table->foreignId('updated_by')->nullable()->index('mr_episodes_updated_by_fk');
            $table->timestamps();
        });

        Schema::create('medical_form_instances', function (Blueprint $table) {
            $table->engine('InnoDB');
            $table->ulid('id')->primary();
            $table->foreignUlid('episode_id')->constrained('medical_record_episodes', indexName: 'mr_instances_episode_fk')->restrictOnDelete();
            $table->foreignUlid('booking_id')->index('mr_instances_booking_fk');
            $table->string('form_code', 30);
            $table->string('form_revision', 20);
            $table->unsignedSmallInteger('sequence_no')->default(1);
            $table->string('status', 20)->default('in_progress');
            $table->string('source_type', 100)->nullable();
            $table->string('source_id', 36)->nullable();
            $table->foreignId('completed_by')->nullable()->index('mr_instances_completed_by_fk');
            $table->dateTime('completed_at')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('created_by')->nullable()->index('mr_instances_created_by_fk');
            $table->timestamps();

            $table->unique(['episode_id', 'form_code', 'sequence_no'], 'mr_instances_episode_form_seq_unique');
        });

        Schema::create('medical_form_sections', function (Blueprint $table) {
            $table->engine('InnoDB');
            $table->ulid('id')->primary();
            $table->foreignUlid('form_instance_id')->constrained('medical_form_instances', indexName: 'mr_sections_instance_fk')->restrictOnDelete();
            $table->string('section_key', 50);
            $table->string('status', 20)->default('draft');
            $table->json('data')->nullable();
            $table->unsignedInteger('data_version')->default(0);
            $table->dateTime('submitted_at')->nullable();
            $table->foreignId('submitted_by')->nullable()->index('mr_sections_submitted_by_fk');
            $table->dateTime('signed_at')->nullable();
            $table->foreignId('signed_by')->nullable()->index('mr_sections_signed_by_fk');
            $table->dateTime('workflow_timestamp')->nullable();
            $table->dateTime('available_at')->nullable();
            $table->boolean('out_of_sequence')->default(false);
            $table->timestamps();

            $table->unique(['form_instance_id', 'section_key'], 'mr_sections_instance_key_unique');
        });

        Schema::create('medical_record_signatures', function (Blueprint $table) {
            $table->engine('InnoDB');
            $table->ulid('id')->primary();
            $table->foreignUlid('section_id')->constrained('medical_form_sections', indexName: 'mr_signatures_section_fk')->restrictOnDelete();
            $table->string('action', 20);
            $table->foreignId('user_id')->nullable()->index('mr_signatures_user_fk');
            $table->string('user_name', 150);
            $table->string('role_names', 255)->nullable();
            $table->string('responsibility', 30)->nullable();
            $table->dateTime('signed_at');
            $table->unsignedInteger('data_version');
            $table->json('data_snapshot')->nullable();
            $table->text('reason')->nullable();
            $table->boolean('out_of_sequence')->default(false);
            $table->string('idempotency_key', 100)->nullable()->unique('mr_signatures_idempotency_unique');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('medical_record_tracking', function (Blueprint $table) {
            $table->engine('InnoDB');
            $table->ulid('id')->primary();
            $table->foreignUlid('episode_id')->constrained('medical_record_episodes', indexName: 'mr_tracking_episode_fk')->restrictOnDelete();
            $table->dateTime('moved_at');
            $table->string('from_location', 150);
            $table->string('to_location', 150);
            $table->string('delivered_by_name', 150);
            $table->string('received_by_name', 150);
            $table->unsignedSmallInteger('page_count')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->index('mr_tracking_created_by_fk');
            $table->string('idempotency_key', 100)->nullable()->unique('mr_tracking_idempotency_unique');
            $table->timestamp('created_at')->nullable();
        });

        $this->addExternalKeys();
    }

    /**
     * Foreign keys to existing tables (bookings, users), added only where the
     * referenced table can carry one: InnoDB with an index on the column.
     * Some installs hold these tables as MyISAM (or lost their primary key in
     * an import); there the columns keep their indexes and integrity is kept
     * by the application, so the migration never fails on legacy tables.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: string}>
     */
    private const EXTERNAL_KEYS = [
        ['medical_record_episodes', 'booking_id', 'bookings', 'mr_episodes_booking_fk', 'restrict'],
        ['medical_record_episodes', 'created_by', 'users', 'mr_episodes_created_by_fk', 'set null'],
        ['medical_record_episodes', 'updated_by', 'users', 'mr_episodes_updated_by_fk', 'set null'],
        ['medical_form_instances', 'booking_id', 'bookings', 'mr_instances_booking_fk', 'restrict'],
        ['medical_form_instances', 'completed_by', 'users', 'mr_instances_completed_by_fk', 'set null'],
        ['medical_form_instances', 'created_by', 'users', 'mr_instances_created_by_fk', 'set null'],
        ['medical_form_sections', 'submitted_by', 'users', 'mr_sections_submitted_by_fk', 'set null'],
        ['medical_form_sections', 'signed_by', 'users', 'mr_sections_signed_by_fk', 'set null'],
        ['medical_record_signatures', 'user_id', 'users', 'mr_signatures_user_fk', 'set null'],
        ['medical_record_tracking', 'created_by', 'users', 'mr_tracking_created_by_fk', 'set null'],
    ];

    private function addExternalKeys(): void
    {
        foreach (self::EXTERNAL_KEYS as [$table, $column, $references, $name, $onDelete]) {
            if (! $this->canReference($references)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($column, $references, $name, $onDelete) {
                $blueprint->foreign($column, $name)->references('id')->on($references)->onDelete($onDelete);
            });
        }
    }

    private function canReference(string $table): bool
    {
        $connection = Schema::getConnection();

        if ($connection->getDriverName() !== 'mysql' && $connection->getDriverName() !== 'mariadb') {
            return true;
        }

        $engine = $connection->selectOne(
            'select ENGINE as engine from information_schema.TABLES where TABLE_SCHEMA = database() and TABLE_NAME = ?',
            [$connection->getTablePrefix().$table],
        )?->engine;

        $indexed = $connection->selectOne(
            'select count(*) as n from information_schema.STATISTICS where TABLE_SCHEMA = database() and TABLE_NAME = ? and COLUMN_NAME = ? and SEQ_IN_INDEX = 1',
            [$connection->getTablePrefix().$table, 'id'],
        )?->n;

        return strtolower((string) $engine) === 'innodb' && (int) $indexed > 0;
    }

    public function down(): void
    {
        Schema::dropIfExists('medical_record_tracking');
        Schema::dropIfExists('medical_record_signatures');
        Schema::dropIfExists('medical_form_sections');
        Schema::dropIfExists('medical_form_instances');
        Schema::dropIfExists('medical_record_episodes');
    }
};
