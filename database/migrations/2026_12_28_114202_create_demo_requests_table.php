<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demo_requests', function (Blueprint $table) {
            $table->id();
            $table->string('intent', 20);
            $table->string('full_name', 120);
            $table->string('organization_name', 160);
            $table->string('organization_type', 40);
            $table->string('job_title', 120);
            $table->string('phone', 30);
            $table->string('email', 160);
            $table->text('message')->nullable();
            $table->string('locale', 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('demo_requests');
    }
};
