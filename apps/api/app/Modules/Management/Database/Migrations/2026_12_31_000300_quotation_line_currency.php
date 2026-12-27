<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/* Every money column sits beside its own currency code. A quotation line carries the currency of its quotation. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotation_lines', fn ($t) => $t->char('currency', 3)->nullable());
        DB::statement('update quotation_lines l set currency = q.currency from quotations q where q.id = l.quotation_id');
        DB::statement('alter table quotation_lines alter column currency set not null');
    }

    public function down(): void
    {
        Schema::table('quotation_lines', fn ($t) => $t->dropColumn('currency'));
    }
};
