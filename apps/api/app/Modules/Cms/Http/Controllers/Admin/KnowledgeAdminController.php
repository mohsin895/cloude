<?php

declare(strict_types=1);

namespace App\Modules\Cms\Http\Controllers\Admin;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ApiResponse;
use App\Modules\Cms\Models\Faq;
use App\Modules\Cms\Models\KbArticle;
use App\Modules\Cms\Models\KbCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Staff editing of the knowledge base, troubleshooting guides and FAQs. Saving revalidates the public site cache. */
final class KnowledgeAdminController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): JsonResponse
    {
        return ApiResponse::ok([
            'categories' => KbCategory::query()->orderBy('sort')->orderBy('name')->get(['id', 'slug', 'name', 'description', 'sort']),
            'articles' => KbArticle::query()->orderBy('kb_category_id')->orderBy('sort')->get(['id', 'kb_category_id', 'slug', 'title', 'summary', 'body_md', 'status', 'kind', 'product_scope', 'sort', 'views', 'helpful_yes', 'helpful_no', 'published_at', 'updated_at']),
            'faqs' => Faq::query()->orderBy('scope')->orderBy('sort')->get(['id', 'scope', 'question', 'answer_md', 'sort', 'published']),
        ]);
    }

    public function saveCategory(Request $request, ?string $category = null): JsonResponse
    {
        $d = $request->validate(['slug' => ['required', 'string', 'regex:/^[a-z0-9-]{2,80}$/', Rule::unique('kb_categories', 'slug')->ignore($category)], 'name' => ['required', 'string', 'max:120'], 'description' => ['required', 'string', 'max:300'], 'sort' => ['sometimes', 'integer', 'between:0,1000']]);
        $m = $category ? KbCategory::query()->findOrFail($category) : new KbCategory;
        $m->fill($d)->save();
        $this->audit->record('kb.category.saved', $m, null, $m->only(['slug', 'name']), []);

        return $this->index();
    }

    public function saveArticle(Request $request, ?string $article = null): JsonResponse
    {
        $d = $request->validate([
            'kb_category_id' => ['required', 'string', Rule::exists('kb_categories', 'id')], 'slug' => ['required', 'string', 'regex:/^[a-z0-9-]{2,160}$/', Rule::unique('kb_articles', 'slug')->ignore($article)],
            'title' => ['required', 'string', 'max:200'], 'summary' => ['required', 'string', 'max:300'], 'body_md' => ['required', 'string', 'max:100000'],
            'status' => ['required', Rule::in(['draft', 'published'])], 'kind' => ['required', Rule::in(['article', 'troubleshooting'])], 'product_scope' => ['sometimes', 'nullable', 'string', 'regex:/^[a-z0-9_-]{2,40}$/'], 'sort' => ['sometimes', 'integer', 'between:0,1000'],
        ]);
        $m = $article ? KbArticle::query()->findOrFail($article) : new KbArticle;
        $wasPublished = $m->exists && $m->status === 'published';
        $m->fill($d + ['published_at' => $d['status'] === 'published' ? ($m->published_at ?? now()) : null])->save();
        $this->audit->record('kb.article.saved', $m, null, $m->only(['slug', 'title', 'status', 'kind']), ['was_published' => $wasPublished]);

        return $this->index();
    }

    public function deleteArticle(string $article): JsonResponse
    {
        $m = KbArticle::query()->findOrFail($article);
        $m->delete();
        $this->audit->record('kb.article.deleted', $m, $m->only(['slug', 'title']), null, []);

        return $this->index();
    }

    public function saveFaq(Request $request, ?string $faq = null): JsonResponse
    {
        $d = $request->validate(['scope' => ['required', 'string', 'regex:/^[a-z0-9:-]{1,64}$/'], 'question' => ['required', 'string', 'max:300'], 'answer_md' => ['required', 'string', 'max:20000'], 'sort' => ['sometimes', 'integer', 'between:0,1000'], 'published' => ['sometimes', 'boolean']]);
        $m = $faq ? Faq::query()->findOrFail($faq) : new Faq;
        $m->fill($d)->save();
        $this->audit->record('faq.saved', $m, null, $m->only(['scope', 'question', 'published']), []);

        return $this->index();
    }

    public function deleteFaq(string $faq): JsonResponse
    {
        Faq::query()->findOrFail($faq)->delete();

        return $this->index();
    }
}
