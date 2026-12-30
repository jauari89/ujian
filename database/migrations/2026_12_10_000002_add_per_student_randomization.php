<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exams', function (Blueprint $table) {
            $table->boolean('randomize_per_student')->default(false);
            $table->json('question_selection')->nullable();
            $table->boolean('shuffle_choice_options')->default(false);
        });
        Schema::table('attempts', function (Blueprint $table) {
            $table->json('question_selection')->nullable();
        });
        Schema::table('attempt_answers', function (Blueprint $table) {
            $table->json('option_order')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('attempt_answers', fn (Blueprint $table) => $table->dropColumn('option_order'));
        Schema::table('attempts', fn (Blueprint $table) => $table->dropColumn('question_selection'));
        Schema::table('exams', fn (Blueprint $table) => $table->dropColumn(['randomize_per_student', 'question_selection', 'shuffle_choice_options']));
    }
};
