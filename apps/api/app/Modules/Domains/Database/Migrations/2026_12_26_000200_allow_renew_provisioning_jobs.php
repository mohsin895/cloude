<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** A paid domain renewal is fulfilled by a provisioning job with the action "renew". */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE provisioning_jobs DROP CONSTRAINT IF EXISTS provisioning_jobs_action_check');
        DB::statement("ALTER TABLE provisioning_jobs ADD CONSTRAINT provisioning_jobs_action_check CHECK (action IN ('create','suspend','unsuspend','terminate','reinstall','resize','power','sync','renew'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE provisioning_jobs DROP CONSTRAINT IF EXISTS provisioning_jobs_action_check');
        DB::statement("ALTER TABLE provisioning_jobs ADD CONSTRAINT provisioning_jobs_action_check CHECK (action IN ('create','suspend','unsuspend','terminate','reinstall','resize','power','sync'))");
    }
};
