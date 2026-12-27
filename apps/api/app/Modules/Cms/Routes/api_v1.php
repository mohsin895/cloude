<?php

declare(strict_types=1);

use App\Modules\Cms\Http\Controllers\Admin\KnowledgeAdminController;
use App\Modules\Cms\Http\Controllers\PublicCmsController;
use Illuminate\Support\Facades\Route;

Route::prefix('public')->as('public.')->controller(PublicCmsController::class)->group(function () {
    Route::get('testimonials', 'testimonials')->name('testimonials');
    Route::get('faqs', 'faqs')->name('faqs');
    Route::get('redirects', 'redirects')->name('redirects');
    Route::get('posts', 'posts')->name('posts');
    Route::get('posts/{slug}', 'post')->where('slug', '[a-z0-9-]+')->name('posts.show');
    Route::get('kb/categories', 'kbCategories')->name('kb.categories');
    Route::get('kb/search', 'kbSearch')->middleware('throttle:60,1')->name('kb.search');
    Route::post('kb/articles/{slug}/vote', 'kbVote')->middleware(['site.key', 'throttle:30,1'])->where('slug', '[a-z0-9-]+')->name('kb.vote');
    Route::get('kb/articles/{slug}', 'kbArticle')->where('slug', '[a-z0-9-]+')->name('kb.articles.show');
    Route::get('pages/{slug}', 'page')->where('slug', '[a-z0-9-]+')->name('pages.show');
});

Route::prefix('staff/knowledge')->as('staff.knowledge.')->middleware(['auth:sanctum', 'actor:staff', 'staff.ip', 'staff.mfa', 'staff.activity', 'permission:cms.manage'])->controller(KnowledgeAdminController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('categories', 'saveCategory')->name('categories.create');
    Route::put('categories/{category}', 'saveCategory')->name('categories.update');
    Route::post('articles', 'saveArticle')->name('articles.create');
    Route::put('articles/{article}', 'saveArticle')->name('articles.update');
    Route::delete('articles/{article}', 'deleteArticle')->name('articles.delete');
    Route::post('faqs', 'saveFaq')->name('faqs.create');
    Route::put('faqs/{faq}', 'saveFaq')->name('faqs.update');
    Route::delete('faqs/{faq}', 'deleteFaq')->name('faqs.delete');
});
