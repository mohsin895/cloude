<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/* Phase 14: troubleshooting guides, full-text search, helpful votes. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kb_articles', function (Blueprint $table) {
            $table->string('kind', 20)->default('article');       // article or troubleshooting
            $table->string('product_scope', 40)->nullable();      // hosting, vps, domains, email, billing ...
            $table->integer('views')->default(0);
            $table->integer('helpful_yes')->default(0);
            $table->integer('helpful_no')->default(0);
        });
        DB::statement("ALTER TABLE kb_articles ADD CONSTRAINT kb_articles_kind_check CHECK (kind IN ('article','troubleshooting'))");
        DB::statement("ALTER TABLE kb_articles ADD COLUMN search tsvector GENERATED ALWAYS AS (setweight(to_tsvector('english', coalesce(title,'')),'A') || setweight(to_tsvector('english', coalesce(summary,'')),'B') || setweight(to_tsvector('english', coalesce(body_md,'')),'C')) STORED");
        DB::statement('CREATE INDEX kb_articles_search_idx ON kb_articles USING GIN (search)');

        Schema::create('kb_feedback', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('kb_article_id')->constrained('kb_articles')->cascadeOnDelete();
            $table->char('voter_hash', 64);
            $table->boolean('helpful');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['kb_article_id', 'voter_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kb_feedback');
        DB::statement('DROP INDEX IF EXISTS kb_articles_search_idx');
        DB::statement('ALTER TABLE kb_articles DROP COLUMN IF EXISTS search');
        DB::statement('ALTER TABLE kb_articles DROP CONSTRAINT IF EXISTS kb_articles_kind_check');
        Schema::table('kb_articles', function (Blueprint $table) {
            $table->dropColumn(['kind', 'product_scope', 'views', 'helpful_yes', 'helpful_no']);
        });
    }
};
