<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Why the stronger model was asked for a second opinion (cascade), or why it was not. */
    public function up(): void
    {
        Schema::table('openai_editor_reviews', function (Blueprint $table) {
            $table->string('second_opinion', 400)->nullable()->after('decision');
        });
    }

    public function down(): void
    {
        Schema::table('openai_editor_reviews', function (Blueprint $table) {
            $table->dropColumn('second_opinion');
        });
    }
};
