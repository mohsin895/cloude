<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* A separate marker for the "resolved" e-mail, so the start and the end of an incident are each sent exactly once. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('status_incidents', function (Blueprint $table) {
            $table->timestampTz('resolution_notified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('status_incidents', function (Blueprint $table) {
            $table->dropColumn('resolution_notified_at');
        });
    }
};
