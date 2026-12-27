<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** An alert that names a webhook endpoint must point at one that exists. Deleting the endpoint keeps the alert. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('UPDATE integration_alerts SET webhook_endpoint_id = NULL WHERE webhook_endpoint_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM webhook_endpoints w WHERE w.id = integration_alerts.webhook_endpoint_id)');
        Schema::table('integration_alerts', function ($t) {
            $t->index('webhook_endpoint_id');
            $t->foreign('webhook_endpoint_id')->references('id')->on('webhook_endpoints')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('integration_alerts', function ($t) {
            $t->dropForeign(['webhook_endpoint_id']);
            $t->dropIndex(['webhook_endpoint_id']);
        });
    }
};
