<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Analytics module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // DailyMetric
        Schema::create('daily_metrics', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->date('date');
            $table->string('metric', 64);
            $table->string('dimension_key', 64)->default('all');
            $table->jsonb('dimensions')->nullable();
            $table->decimal('value', 20, 4);
            $table->unique(['date', 'metric', 'dimension_key']);
            $table->timestampsTz();
        });

        // usage_samples: high-volume metering, range-partitioned by month. Partitions for the coming months
        // are created by `php artisan analytics:partitions` (scheduled daily); a DEFAULT partition catches strays.
        DB::unprepared(<<<'SQL'
            CREATE TABLE usage_samples (
                id char(26) NOT NULL,
                service_id char(26) NOT NULL REFERENCES services(id) ON DELETE CASCADE,
                metric varchar(64) NOT NULL,
                value numeric(20,6) NOT NULL,
                sampled_at timestamptz NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (id, sampled_at)
            ) PARTITION BY RANGE (sampled_at);
            CREATE INDEX usage_samples_service_metric_idx ON usage_samples (service_id, metric, sampled_at);
            CREATE TABLE usage_samples_default PARTITION OF usage_samples DEFAULT;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS usage_samples CASCADE;');
        Schema::dropIfExists('daily_metrics');
    }
};
