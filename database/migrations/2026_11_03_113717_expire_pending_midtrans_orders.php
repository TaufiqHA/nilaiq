<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Orders created before the DOKU cutover can no longer be reconciled
        // because the Midtrans integration has been removed.
        DB::table('orders')
            ->where('status', 'pending')
            ->update(['status' => 'expire']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Intentionally irreversible: the original pending state cannot be
        // restored without knowing which orders were settled elsewhere.
    }
};
