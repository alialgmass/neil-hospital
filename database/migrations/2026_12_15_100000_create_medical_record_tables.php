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
            $table->foreignUlid('booking_id')->unique('mr_episodes_booking_unique')->constrained('bookings', indexName: 'mr_episodes_booking_fk')->restrictOnDelete();
            $table->string('file_no', 20)->index('mr_episodes_file_no_idx');
            $table->string('dept', 20);
            $table->dateTime('admitted_at');
            $table->dateTime('discharged_at')->nullable();
            $table->string('status', 20)->default('open');
            $table->text('close_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users', indexName: 'mr_episodes_created_by_fk')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users', indexName: 'mr_episodes_updated_by_fk')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('medical_form_instances', function (Blueprint $table) {
            $table->engine('InnoDB');
            $table->ulid('id')->primary();
            $table->foreignUlid('episode_id')->constrained('medical_record_episodes', indexName: 'mr_instances_episode_fk')->restrictOnDelete();
            $table->foreignUlid('booking_id')->constrained('bookings', indexName: 'mr_instances_booking_fk')->restrictOnDelete();
            $table->string('form_code', 30);
            $table->string('form_revision', 20);
            $table->unsignedSmallInteger('sequence_no')->default(1);
            $table->string('status', 20)->default('in_progress');
            $table->string('source_type', 100)->nullable();
            $table->string('source_id', 36)->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users', indexName: 'mr_instances_completed_by_fk')->nullOnDelete();
            $table->dateTime('completed_at')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users', indexName: 'mr_instances_created_by_fk')->nullOnDelete();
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
            $table->foreignId('submitted_by')->nullable()->constrained('users', indexName: 'mr_sections_submitted_by_fk')->nullOnDelete();
            $table->dateTime('signed_at')->nullable();
            $table->foreignId('signed_by')->nullable()->constrained('users', indexName: 'mr_sections_signed_by_fk')->nullOnDelete();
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
            $table->foreignId('user_id')->nullable()->constrained('users', indexName: 'mr_signatures_user_fk')->nullOnDelete();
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
            $table->foreignId('created_by')->nullable()->constrained('users', indexName: 'mr_tracking_created_by_fk')->nullOnDelete();
            $table->string('idempotency_key', 100)->nullable()->unique('mr_tracking_idempotency_unique');
            $table->timestamp('created_at')->nullable();
        });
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
