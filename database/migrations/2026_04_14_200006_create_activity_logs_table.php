<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Activity logs live on their own connection (the "logs" SQLite file by
     * default), so user_id carries no foreign key to the main users table.
     */
    public function getConnection(): ?string
    {
        return config('activity-log.connection');
    }

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());

        if ($schema->hasTable('activity_logs')) {
            return;
        }

        $schema->create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name', 150)->nullable();    // snapshot — survives user deletion
            $table->string('action', 30);                   // created, updated, deleted, etc.
            $table->string('module', 60);                   // booking, clinic, surgery, …
            $table->string('record_id', 40)->nullable();    // ULID or int of affected row
            $table->string('description', 500)->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['module', 'record_id']);
            $table->index('user_id');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('activity_logs');
    }
};
