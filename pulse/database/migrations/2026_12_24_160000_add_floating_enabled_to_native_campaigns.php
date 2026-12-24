<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Independent on/off for the floating (bottom-right) native ad, separate from
 * the campaign's master switch and from the in-article placements.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('native_campaigns', function (Blueprint $table) {
            $table->boolean('floating_enabled')->default(true)->after('is_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('native_campaigns', function (Blueprint $table) {
            $table->dropColumn('floating_enabled');
        });
    }
};
