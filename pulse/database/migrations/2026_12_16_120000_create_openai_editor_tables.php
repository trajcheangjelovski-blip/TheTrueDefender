<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every OpenAI editor call: reserved at its worst case before the call, settled at the billed cost after.
        Schema::create('openai_editor_ledger', function (Blueprint $table) {
            $table->id();
            $table->string('month', 7)->index();                 // YYYY-MM (UTC)
            $table->foreignId('post_id')->nullable()->index();
            $table->string('stage', 40);                         // review | research_review | preview | connection_test
            $table->string('status', 12)->index();               // reserved | charged | released
            $table->string('model', 60)->nullable();
            $table->decimal('reserved_usd', 10, 5)->default(0);
            $table->decimal('charged_usd', 10, 5)->default(0);
            $table->unsignedInteger('prompt_tokens')->default(0);
            $table->unsignedInteger('completion_tokens')->default(0);
            $table->string('note', 255)->nullable();
            $table->timestamps();
        });

        // One row per article attempt the editor looked at (or skipped), for the admin monitor.
        Schema::create('openai_editor_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->nullable()->index();
            $table->string('outcome', 30)->index();              // approved | corrected | held | sent_back | skipped
            $table->string('decision', 30)->nullable();          // the model's last decision
            $table->string('reason_code', 40)->nullable()->index();
            $table->text('reason')->nullable();
            $table->string('model', 60)->nullable();
            $table->boolean('priority')->default(false);
            $table->json('priority_reasons')->nullable();
            $table->unsignedTinyInteger('calls')->default(0);
            $table->unsignedTinyInteger('searches')->default(0);
            $table->unsignedInteger('prompt_tokens')->default(0);
            $table->unsignedInteger('completion_tokens')->default(0);
            $table->decimal('usd', 10, 5)->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->json('original')->nullable();                // the local (Ollama) draft fields
            $table->json('corrected')->nullable();               // the fields after the editor's changes
            $table->json('edits')->nullable();                   // applied: type, field, before, after, reason, quote, source
            $table->json('dropped')->nullable();                 // rejected corrections and why
            $table->json('concerns')->nullable();                // unresolved factual concerns
            $table->json('search_requests')->nullable();
            $table->json('sources')->nullable();                 // sources consulted (name, url, dates, added_by_search)
            $table->timestamps();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('openai_editor_reviews');
        Schema::dropIfExists('openai_editor_ledger');
    }
};
