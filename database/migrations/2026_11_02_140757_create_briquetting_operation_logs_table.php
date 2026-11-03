<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('briquetting_operation_log_masters', function (Blueprint $table) {
            $table->id();
            $table->string('mapping_value', 32)->unique();
            $table->string('code', 16)->index();
            $table->string('category', 16);
            $table->text('description');
            $table->text('recommended_action')->nullable();
            $table->timestamps();
        });

        Schema::create('briquetting_operation_logs', function (Blueprint $table) {
            $table->id();
            $table->dateTime('timestamp', 3)->index();
            $table->string('thread_source');
            $table->string('log_level', 16);
            $table->string('component_modul');
            $table->longText('message_detail');
            $table->foreignId('master_id')
                ->constrained('briquetting_operation_log_masters')
                ->restrictOnDelete();
            $table->timestamps();

            $table->index(['log_level', 'timestamp']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('briquetting_operation_logs');
        Schema::dropIfExists('briquetting_operation_log_masters');
    }
};
