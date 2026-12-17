<?php

use App\Support\CrmOldListMove;
use Illuminate\Database\Migrations\Migration;

/**
 * The CRM is gone (2026-12-17): Joy, George and Herbert go to anee.io's old-list onboarding as
 * waiting people. It never starts the onboarding, and moves nobody while it is switched on.
 * The outcome is written to the log ("CRM old list move: ..."). Nothing to undo.
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            CrmOldListMove::run();
        } catch (\Throwable $e) {
            // A deploy must never fail over three people; the log says what happened.
            \Illuminate\Support\Facades\Log::warning('CRM old list move failed: ' . $e->getMessage());
        }
    }

    public function down(): void
    {
    }
};
