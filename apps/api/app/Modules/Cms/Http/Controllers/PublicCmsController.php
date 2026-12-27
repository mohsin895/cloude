<?php

declare(strict_types=1);

namespace App\Modules\Cms\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Core\Support\Time\TimePresenter;
use App\Modules\Cms\Models\CmsPage;
use App\Modules\Cms\Models\Faq;
use App\Modules\Cms\Models\KbArticle;
use App\Modules\Cms\Models\KbCategory;
use App\Modules\Cms\Models\Post;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\Testimonial;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PublicCmsController
{
    private const POSTS_PER_PAGE = 9;

    public function __construct(private readonly TimePresenter $time) {}

    /** Only published quotes with recorded consent and evidence (enforced by a CHECK constraint too). */
    public function testimonials(): JsonResponse
    {
        return ApiResponse::ok(Testimonial::query()
            ->where('published', true)->whereNotNull('consent_recorded_at')->whereNotNull('consent_evidence_path')
            ->orderBy('sort')->get()
            ->map(fn (Testimonial $t) => [
                'id' => $t->id, 'quote' => $t->quote, 'author_name' => $t->author_name,
                'author_title' => $t->author_title, 'company' => $t->company, 'source_url' => $t->source_url,
            ])->values());
    }

    public function faqs(Request $request): JsonResponse
    {
        $scope = (string) $request->query('scope', 'home');
        $scope = preg_match('/^[a-z0-9:-]{1,64}$/', $scope) ? $scope : 'home';
        $query = fn (string $s) => Faq::query()->where('published', true)->where('scope', $s)->orderBy('sort')->get();
        $faqs = $query($scope);
        if ($faqs->isEmpty() && $scope !== 'general') {
            $faqs = $query('general');
        }

        return ApiResponse::ok($faqs->map(fn (Faq $f) => ['id' => $f->id, 'question' => $f->question, 'answer_md' => $f->answer_md])->values());
    }

    public function posts(Request $request): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:1000'], 'category' => ['sometimes', 'nullable', 'string', 'max:80']]);
        $page = (int) $request->query('page', 1);
        $base = $this->publishedPosts()
            ->when($request->query('category'), fn (Builder $q, $c) => $q->whereHas('postCategory', fn ($q) => $q->where('slug', $c)));
        $total = (clone $base)->count();
        $items = $base->with('postCategory')->orderByDesc('published_at')
            ->forPage($page, self::POSTS_PER_PAGE)->get()
            ->map(fn (Post $p) => $this->postSummary($p))->values();

        return ApiResponse::ok(['items' => $items, 'page' => $page, 'pages' => max(1, (int) ceil($total / self::POSTS_PER_PAGE)), 'total' => $total]);
    }

    public function post(string $slug): JsonResponse
    {
        $post = $this->publishedPosts()->with('postCategory')->where('slug', $slug)->first()
            ?? throw ApiException::make('cms.post_not_found', 'Post not found.', 404);

        return ApiResponse::ok($this->postSummary($post) + ['body_md' => $post->body_md, 'updated_at' => $this->time->iso($post->updated_at)]);
    }

    public function kbCategories(): JsonResponse
    {
        return ApiResponse::ok(KbCategory::query()->orderBy('sort')->orderBy('name')
            ->with(['articles' => fn ($q) => $q->where('status', 'published')->orderBy('sort')->orderBy('title')])
            ->get()
            ->map(fn (KbCategory $c) => [
                'slug' => $c->slug, 'name' => $c->name, 'description' => $c->description,
                'articles' => $c->articles->map(fn (KbArticle $a) => ['slug' => $a->slug, 'title' => $a->title, 'summary' => $a->summary, 'kind' => $a->kind, 'product_scope' => $a->product_scope])->values(),
            ])->values());
    }

    public function kbArticle(string $slug): JsonResponse
    {
        $a = KbArticle::query()->with('kbCategory')->where('status', 'published')->where('slug', $slug)->first()
            ?? throw ApiException::make('cms.article_not_found', 'Article not found.', 404);
        DB::table('kb_articles')->where('id', $a->id)->increment('views');

        return ApiResponse::ok([
            'slug' => $a->slug, 'title' => $a->title, 'summary' => $a->summary,
            'category_slug' => $a->kbCategory->slug, 'category_name' => $a->kbCategory->name,
            'body_md' => $a->body_md, 'updated_at' => $this->time->iso($a->updated_at),
            'kind' => $a->kind, 'product_scope' => $a->product_scope,
            'helpful' => ['yes' => (int) $a->helpful_yes, 'no' => (int) $a->helpful_no],
            'related' => KbArticle::query()->where('status', 'published')->where('kb_category_id', $a->kb_category_id)->where('id', '!=', $a->id)->orderBy('sort')->limit(4)->get()
                ->map(fn (KbArticle $r) => ['slug' => $r->slug, 'title' => $r->title, 'kind' => $r->kind])->values(),
        ]);
    }

    /** Full-text search over published articles and troubleshooting guides (Postgres tsvector, ranked). */
    public function kbSearch(Request $request): JsonResponse
    {
        $d = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100'], 'kind' => ['sometimes', 'nullable', 'in:article,troubleshooting'], 'scope' => ['sometimes', 'nullable', 'string', 'max:40']]);
        $rows = DB::table('kb_articles as a')->join('kb_categories as c', 'c.id', '=', 'a.kb_category_id')->where('a.status', 'published')
            ->whereRaw("a.search @@ websearch_to_tsquery('english', ?)", [$d['q']])
            ->when($d['kind'] ?? null, fn ($q, $v) => $q->where('a.kind', $v))->when($d['scope'] ?? null, fn ($q, $v) => $q->where('a.product_scope', $v))
            ->selectRaw("a.slug, a.title, a.summary, a.kind, a.product_scope, c.name as category, ts_rank(a.search, websearch_to_tsquery('english', ?)) as rank", [$d['q']])
            ->orderByDesc('rank')->limit(20)->get();

        return ApiResponse::ok($rows->map(fn ($r) => ['slug' => $r->slug, 'title' => $r->title, 'summary' => $r->summary, 'kind' => $r->kind, 'product_scope' => $r->product_scope, 'category' => $r->category])->values(), ['query' => $d['q']]);
    }

    /** One vote per visitor per article; voting again changes the vote. Visitors are told apart by a salted hash, never stored raw. */
    public function kbVote(Request $request, string $slug): JsonResponse
    {
        $d = $request->validate(['helpful' => ['required', 'boolean']]);
        $a = KbArticle::query()->where('status', 'published')->where('slug', $slug)->first() ?? throw ApiException::make('cms.article_not_found', 'Article not found.', 404);
        $voter = hash('sha256', $a->id.'|'.$request->ip().'|'.$request->userAgent().'|'.config('app.key'));
        DB::transaction(function () use ($a, $voter, $d) {
            DB::table('kb_feedback')->upsert([['id' => strtolower((string) Str::ulid()), 'kb_article_id' => $a->id, 'voter_hash' => $voter, 'helpful' => (bool) $d['helpful'], 'created_at' => now()]], ['kb_article_id', 'voter_hash'], ['helpful']);
            $yes = DB::table('kb_feedback')->where('kb_article_id', $a->id)->where('helpful', true)->count();
            $no = DB::table('kb_feedback')->where('kb_article_id', $a->id)->where('helpful', false)->count();
            DB::table('kb_articles')->where('id', $a->id)->update(['helpful_yes' => $yes, 'helpful_no' => $no]);
        });

        return ApiResponse::ok(['helpful' => ['yes' => (int) DB::table('kb_articles')->where('id', $a->id)->value('helpful_yes'), 'no' => (int) DB::table('kb_articles')->where('id', $a->id)->value('helpful_no')]]);
    }

    /**
     * Redirect rules for the website. Only same-site paths are published: a rule whose target leaves the site is not served here, so a mistyped
     * or malicious entry cannot turn the website into an open redirector.
     */
    public function redirects(): JsonResponse
    {
        $rows = Redirect::query()->orderBy('from_path')->limit(2000)->get(['from_path', 'to_path', 'status_code'])
            ->filter(fn (Redirect $r) => str_starts_with($r->from_path, '/') && ! str_starts_with($r->from_path, '//')
                && str_starts_with($r->to_path, '/') && ! str_starts_with($r->to_path, '//') && ! str_contains($r->to_path, '\\'))
            ->map(fn (Redirect $r) => ['from' => $r->from_path, 'to' => $r->to_path, 'status' => $r->status_code])->values();

        return ApiResponse::ok($rows);
    }

    /** Legal and company pages. Drafts are served with status "draft" so the site can label them. */
    public function page(string $slug): JsonResponse
    {
        $p = CmsPage::query()->where('slug', $slug)->first()
            ?? throw ApiException::make('cms.page_not_found', 'Page not found.', 404);

        return ApiResponse::ok([
            'slug' => $p->slug, 'title' => $p->title, 'body_md' => $p->body_md, 'status' => $p->status,
            'version' => $p->version, 'effective_date' => $p->effective_date?->toDateString(),
            'updated_at' => $this->time->iso($p->updated_at),
        ]);
    }

    /** @return Builder<Post> */
    private function publishedPosts(): Builder
    {
        return Post::query()->whereIn('status', ['published', 'scheduled'])->where('published_at', '<=', now());
    }

    /** @return array<string, mixed> */
    private function postSummary(Post $p): array
    {
        return [
            'slug' => $p->slug, 'title' => $p->title, 'excerpt' => $p->excerpt,
            'category' => $p->postCategory->name, 'author' => $p->author_name,
            'published_at' => $this->time->iso($p->published_at), 'reading_minutes' => $p->reading_minutes,
        ];
    }
}
