<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One OpenAI editor call in the monthly spending ledger (App\Support\EditorBudget). */
class EditorLedgerEntry extends Model
{
    protected $table = 'openai_editor_ledger';

    protected $guarded = [];

    protected $casts = ['reserved_usd' => 'float', 'charged_usd' => 'float'];
}
