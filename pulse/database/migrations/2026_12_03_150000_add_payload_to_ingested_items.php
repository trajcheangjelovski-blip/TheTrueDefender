<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ingested_items', function (Blueprint $table) {
            $table->json('payload')->nullable();   // feed item kept for the ranked queue
        });
    }

    public function down(): void
    {
        Schema::table('ingested_items', function (Blueprint $table) {
            $table->dropColumn('payload');
        });
    }
};
