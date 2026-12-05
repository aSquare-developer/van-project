<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inspection_attempts', function (Blueprint $table): void {
            $table->string('sent_path')->nullable();
            $table->string('gate_model')->nullable();
            $table->string('gate_class')->nullable();
            $table->float('gate_confidence')->nullable();
            $table->string('gate_outcome', 20)->nullable();
        });
        Schema::create('inspection_attempt_calls', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inspection_attempt_id')->constrained()->cascadeOnDelete();
            $table->string('role', 10);
            $table->string('model_id')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('outcome', 40);
            $table->longText('response_body')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['inspection_attempt_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inspection_attempt_calls');
        Schema::table('inspection_attempts', function (Blueprint $table): void {
            $table->dropColumn(['sent_path', 'gate_model', 'gate_class', 'gate_confidence', 'gate_outcome']);
        });
    }
};
