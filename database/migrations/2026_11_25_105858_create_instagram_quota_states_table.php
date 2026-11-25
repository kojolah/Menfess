<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('instagram_quota_states', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('quota_usage')->default(0);
            $table->unsignedSmallInteger('quota_total')->default(50);
            $table->unsignedInteger('quota_duration')->default(86400);
            $table->string('status', 32)->default('ok')->index();
            $table->string('last_error', 255)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('instagram_quota_states');
    }
};
