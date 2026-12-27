<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/* One commission per affiliate and order: accrual can be re-run safely. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE UNIQUE INDEX commissions_affiliate_order_unique ON commissions (affiliate_id, order_id) WHERE order_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS commissions_affiliate_order_unique');
    }
};
