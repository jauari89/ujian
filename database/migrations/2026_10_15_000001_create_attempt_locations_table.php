<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attempt_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attempt_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20);
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('accuracy_m', 10, 2)->nullable();
            $table->string('source', 20);
            $table->timestamp('recorded_at');
            $table->index(['attempt_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attempt_locations');
    }
};
