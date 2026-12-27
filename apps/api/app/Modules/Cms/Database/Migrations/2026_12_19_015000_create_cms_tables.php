<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Cms module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // CmsPage
        Schema::create('cms_pages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('slug', 120)->unique();
            $table->string('title', 200);
            $table->text('body_md');
            $table->enum('status', ['draft', 'published'])->default('draft');
            $table->string('version', 32);
            $table->date('effective_date')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->jsonb('seo')->nullable();
            $table->foreignUlid('updated_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE cms_pages ADD CONSTRAINT cms_pages_check_1 CHECK (status <> \'published\' OR published_at IS NOT NULL)');

        // PostCategory
        Schema::create('post_categories', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('slug', 80)->unique();
            $table->string('name', 120);
            $table->timestampsTz();
        });

        // Post
        Schema::create('posts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('post_category_id')->constrained('post_categories')->restrictOnDelete();
            $table->string('slug', 160)->unique();
            $table->string('title', 200);
            $table->string('excerpt', 400);
            $table->text('body_md');
            $table->string('author_name', 120);
            $table->enum('status', ['draft', 'scheduled', 'published'])->default('draft');
            $table->timestampTz('published_at')->nullable();
            $table->smallInteger('reading_minutes')->default(1);
            $table->jsonb('seo')->nullable();
            $table->index(['status', 'published_at']);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE posts ADD CONSTRAINT posts_check_1 CHECK (status = \'draft\' OR published_at IS NOT NULL)');

        // KbCategory
        Schema::create('kb_categories', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('slug', 80)->unique();
            $table->string('name', 120);
            $table->string('description', 300);
            $table->integer('sort')->default(0);
            $table->timestampsTz();
        });

        // KbArticle
        Schema::create('kb_articles', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('kb_category_id')->constrained('kb_categories')->restrictOnDelete();
            $table->string('slug', 160)->unique();
            $table->string('title', 200);
            $table->string('summary', 300);
            $table->text('body_md');
            $table->enum('status', ['draft', 'published'])->default('draft');
            $table->timestampTz('published_at')->nullable();
            $table->integer('sort')->default(0);
            $table->timestampsTz();
        });

        // Faq
        Schema::create('faqs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('scope', 64)->index();
            $table->string('question', 300);
            $table->text('answer_md');
            $table->integer('sort')->default(0);
            $table->boolean('published')->default(true);
            $table->timestampsTz();
        });

        // Testimonial
        Schema::create('testimonials', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->text('quote');
            $table->string('author_name', 120);
            $table->string('author_title', 120)->nullable();
            $table->string('company', 160)->nullable();
            $table->string('source_url', 500)->nullable();
            $table->foreignUlid('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->timestampTz('consent_recorded_at')->nullable();
            $table->string('consent_evidence_path', 500)->nullable();
            $table->boolean('published')->default(false);
            $table->integer('sort')->default(0);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE testimonials ADD CONSTRAINT testimonials_check_1 CHECK (NOT published OR (consent_recorded_at IS NOT NULL AND consent_evidence_path IS NOT NULL))');

        // MediaAsset
        Schema::create('media_assets', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('disk', 32);
            $table->string('path', 500);
            $table->string('mime', 127);
            $table->bigInteger('size');
            $table->string('alt_text', 300)->nullable();
            $table->foreignUlid('uploaded_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->unique(['disk', 'path']);
            $table->timestampsTz();
        });

        // Redirect
        Schema::create('redirects', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('from_path', 500)->unique();
            $table->string('to_path', 500);
            $table->smallInteger('status_code')->default(301);
            $table->bigInteger('hits')->default(0);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE redirects ADD CONSTRAINT redirects_check_1 CHECK (status_code IN (301, 302, 307, 308))');
        DB::statement('ALTER TABLE redirects ADD CONSTRAINT redirects_check_2 CHECK (from_path <> to_path)');
    }

    public function down(): void
    {
        Schema::dropIfExists('redirects');
        Schema::dropIfExists('media_assets');
        Schema::dropIfExists('testimonials');
        Schema::dropIfExists('faqs');
        Schema::dropIfExists('kb_articles');
        Schema::dropIfExists('kb_categories');
        Schema::dropIfExists('posts');
        Schema::dropIfExists('post_categories');
        Schema::dropIfExists('cms_pages');
    }
};
