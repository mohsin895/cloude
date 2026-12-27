<?php

declare(strict_types=1);

namespace App\Modules\Management\Services;

use App\Modules\Administration\Models\FeatureFlag;
use App\Modules\Affiliates\Models\Affiliate;
use App\Modules\Cms\Models\CmsPage;
use App\Modules\Cms\Models\Post;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Marketing\Models\Campaign;
use App\Modules\Marketing\Models\Lead;
use App\Modules\Security\Models\AbuseReport;

/**
 * Describes the simple record types the management console edits through one generic screen: which table, who may see and
 * change it, which columns the list shows, how it is searched and sorted, and the form fields with their validation. The
 * API returns this description with the data, so the screens render from the database-backed definition and a new record
 * type is a registry entry, not a new page. Models carry the audit trail.
 *
 * Field `name` may be a dotted path into a JSON column (seo.title is stored inside the `seo` column).
 */
final class ResourceRegistry
{
    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        $status = fn (array $values) => array_map(fn ($v) => ['value' => $v, 'label' => ucfirst(str_replace('_', ' ', $v))], $values);
        $seo = [
            ['name' => 'seo.title', 'label' => 'SEO title', 'type' => 'text', 'rules' => ['nullable', 'string', 'max:70'], 'hint' => 'Shown in search results. Up to about 60 characters.', 'width' => 'full'],
            ['name' => 'seo.description', 'label' => 'SEO description', 'type' => 'textarea', 'rules' => ['nullable', 'string', 'max:200'], 'hint' => 'Up to about 155 characters.', 'width' => 'full'],
        ];
        $currencies = array_map(fn ($c) => ['value' => $c, 'label' => $c], (array) config('nelsis.money.enabled_currencies'));

        return [
            'campaigns' => ['label' => 'Marketing campaigns', 'model' => Campaign::class, 'view' => 'marketing.manage', 'manage' => 'marketing.manage', 'create' => true, 'delete' => true, 'sort' => ['name' => 'name', 'starts_at' => 'starts_at', 'created_at' => 'created_at'], 'default_sort' => '-created_at',
                'search' => ['name', 'slug'], 'filters' => ['channel' => null],
                'columns' => [['key' => 'name', 'label' => 'Campaign'], ['key' => 'slug', 'label' => 'Slug'], ['key' => 'channel', 'label' => 'Channel'], ['key' => 'starts_at', 'label' => 'Starts', 'type' => 'datetime'], ['key' => 'budget', 'label' => 'Budget', 'type' => 'money', 'currency' => 'currency']],
                'fields' => [['name' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'rules' => ['required', 'string', 'max:160'], 'width' => 'half'],
                    ['name' => 'slug', 'label' => 'Slug (utm_campaign)', 'type' => 'text', 'required' => true, 'rules' => ['required', 'regex:/^[a-z0-9][a-z0-9_-]{1,60}$/', 'unique:campaigns,slug,{id}'], 'width' => 'half', 'hint' => 'Matched against utm_campaign on incoming visits.'],
                    ['name' => 'channel', 'label' => 'Channel', 'type' => 'text', 'rules' => ['nullable', 'string', 'max:40'], 'width' => 'third', 'hint' => 'For example email, search, social, partner.'],
                    ['name' => 'starts_at', 'label' => 'Starts', 'type' => 'datetime', 'rules' => ['nullable', 'date'], 'width' => 'third'], ['name' => 'ends_at', 'label' => 'Ends', 'type' => 'datetime', 'rules' => ['nullable', 'date', 'after_or_equal:starts_at'], 'width' => 'third'],
                    ['name' => 'currency', 'label' => 'Budget currency', 'type' => 'select', 'options' => $currencies, 'rules' => ['nullable', 'in:'.implode(',', array_column($currencies, 'value'))], 'width' => 'half'],
                    ['name' => 'budget', 'label' => 'Budget', 'type' => 'money', 'rules' => ['nullable', 'numeric', 'min:0'], 'width' => 'half']]],
            'leads' => ['label' => 'Leads', 'model' => Lead::class, 'view' => 'marketing.manage', 'manage' => 'marketing.manage', 'create' => false, 'delete' => false, 'sort' => ['created_at' => 'created_at', 'status' => 'status', 'name' => 'name'], 'default_sort' => '-created_at',
                'search' => ['name', 'email', 'company', 'reference'], 'filters' => ['status' => ['new', 'contacted', 'qualified', 'won', 'lost', 'spam']],
                'columns' => [['key' => 'reference', 'label' => 'Reference'], ['key' => 'name', 'label' => 'Name'], ['key' => 'email', 'label' => 'Email'], ['key' => 'company', 'label' => 'Company'], ['key' => 'topic', 'label' => 'Topic'], ['key' => 'status', 'label' => 'Status', 'type' => 'status'], ['key' => 'created_at', 'label' => 'Received', 'type' => 'datetime']],
                'fields' => [['name' => 'status', 'label' => 'Status', 'type' => 'select', 'required' => true, 'options' => $status(['new', 'contacted', 'qualified', 'won', 'lost', 'spam']), 'rules' => ['required', 'in:new,contacted,qualified,won,lost,spam'], 'width' => 'half'],
                    ['name' => 'assigned_to', 'label' => 'Assigned to (staff id)', 'type' => 'text', 'rules' => ['nullable', 'exists:staff_users,id'], 'width' => 'half']],
                'readonly' => [['key' => 'message', 'label' => 'Message'], ['key' => 'topic', 'label' => 'Topic'], ['key' => 'utm', 'label' => 'Campaign tags', 'type' => 'json']]],
            'pages' => ['label' => 'Pages (CMS)', 'model' => CmsPage::class, 'view' => 'cms.manage', 'manage' => 'cms.manage', 'create' => true, 'delete' => true, 'sort' => ['title' => 'title', 'updated_at' => 'updated_at', 'status' => 'status'], 'default_sort' => 'title',
                'search' => ['title', 'slug'], 'filters' => ['status' => ['draft', 'published']],
                'columns' => [['key' => 'title', 'label' => 'Title'], ['key' => 'slug', 'label' => 'Slug'], ['key' => 'status', 'label' => 'Status', 'type' => 'status'], ['key' => 'seo.title', 'label' => 'SEO title'], ['key' => 'updated_at', 'label' => 'Updated', 'type' => 'datetime']],
                'fields' => array_merge([['name' => 'title', 'label' => 'Title', 'type' => 'text', 'required' => true, 'rules' => ['required', 'string', 'max:200'], 'width' => 'half'],
                    ['name' => 'slug', 'label' => 'Slug', 'type' => 'text', 'required' => true, 'rules' => ['required', 'regex:/^[a-z0-9][a-z0-9-]{0,98}$/', 'unique:cms_pages,slug,{id}'], 'width' => 'half'],
                    ['name' => 'status', 'label' => 'Status', 'type' => 'select', 'required' => true, 'options' => $status(['draft', 'published']), 'rules' => ['required', 'in:draft,published'], 'width' => 'third'],
                    ['name' => 'version', 'label' => 'Version label', 'type' => 'text', 'rules' => ['nullable', 'string', 'max:20'], 'width' => 'third'], ['name' => 'effective_date', 'label' => 'Effective date', 'type' => 'date', 'rules' => ['nullable', 'date'], 'width' => 'third'],
                    ['name' => 'body_md', 'label' => 'Body (Markdown)', 'type' => 'textarea', 'required' => true, 'rules' => ['required', 'string', 'max:200000'], 'width' => 'full']], $seo)],
            'posts' => ['label' => 'Blog posts', 'model' => Post::class, 'view' => 'cms.manage', 'manage' => 'cms.manage', 'create' => true, 'delete' => true, 'sort' => ['title' => 'title', 'published_at' => 'published_at', 'created_at' => 'created_at'], 'default_sort' => '-created_at',
                'search' => ['title', 'slug', 'author_name'], 'filters' => ['status' => ['draft', 'published']],
                'columns' => [['key' => 'title', 'label' => 'Title'], ['key' => 'author_name', 'label' => 'Author'], ['key' => 'status', 'label' => 'Status', 'type' => 'status'], ['key' => 'published_at', 'label' => 'Published', 'type' => 'datetime'], ['key' => 'seo.description', 'label' => 'SEO description']],
                'fields' => array_merge([['name' => 'title', 'label' => 'Title', 'type' => 'text', 'required' => true, 'rules' => ['required', 'string', 'max:200'], 'width' => 'half'],
                    ['name' => 'slug', 'label' => 'Slug', 'type' => 'text', 'required' => true, 'rules' => ['required', 'regex:/^[a-z0-9][a-z0-9-]{0,98}$/', 'unique:posts,slug,{id}'], 'width' => 'half'],
                    ['name' => 'post_category_id', 'label' => 'Category id', 'type' => 'text', 'rules' => ['nullable', 'exists:post_categories,id'], 'width' => 'third'], ['name' => 'author_name', 'label' => 'Author', 'type' => 'text', 'rules' => ['nullable', 'string', 'max:120'], 'width' => 'third'],
                    ['name' => 'status', 'label' => 'Status', 'type' => 'select', 'required' => true, 'options' => $status(['draft', 'published']), 'rules' => ['required', 'in:draft,published'], 'width' => 'third'],
                    ['name' => 'published_at', 'label' => 'Publish at', 'type' => 'datetime', 'rules' => ['nullable', 'date'], 'width' => 'half'], ['name' => 'reading_minutes', 'label' => 'Reading time (minutes)', 'type' => 'number', 'rules' => ['nullable', 'integer', 'min:1', 'max:120'], 'width' => 'half'],
                    ['name' => 'excerpt', 'label' => 'Excerpt', 'type' => 'textarea', 'rules' => ['nullable', 'string', 'max:300'], 'width' => 'full'],
                    ['name' => 'body_md', 'label' => 'Body (Markdown)', 'type' => 'textarea', 'required' => true, 'rules' => ['required', 'string', 'max:200000'], 'width' => 'full']], $seo)],
            'redirects' => ['label' => 'Redirects (SEO)', 'model' => Redirect::class, 'view' => 'cms.manage', 'manage' => 'cms.manage', 'create' => true, 'delete' => true, 'sort' => ['from_path' => 'from_path', 'hits' => 'hits', 'created_at' => 'created_at'], 'default_sort' => 'from_path',
                'search' => ['from_path', 'to_path'], 'filters' => [],
                'columns' => [['key' => 'from_path', 'label' => 'From'], ['key' => 'to_path', 'label' => 'To'], ['key' => 'status_code', 'label' => 'Code'], ['key' => 'hits', 'label' => 'Hits']],
                'fields' => [['name' => 'from_path', 'label' => 'From path', 'type' => 'text', 'required' => true, 'rules' => ['required', 'string', 'max:300', 'regex:#^/[^\s]*$#', 'unique:redirects,from_path,{id}'], 'width' => 'half', 'hint' => 'Starts with /, for example /old-page.'],
                    ['name' => 'to_path', 'label' => 'To path or URL', 'type' => 'text', 'required' => true, 'rules' => ['required', 'string', 'max:500', 'regex:#^(/|https://)[^\s]*$#', 'different:from_path'], 'width' => 'half'],
                    ['name' => 'status_code', 'label' => 'HTTP status', 'type' => 'select', 'required' => true, 'options' => [['value' => '301', 'label' => '301 permanent'], ['value' => '302', 'label' => '302 temporary'], ['value' => '308', 'label' => '308 permanent'], ['value' => '307', 'label' => '307 temporary']], 'rules' => ['required', 'in:301,302,307,308'], 'width' => 'half']]],
            'feature-flags' => ['label' => 'Feature flags', 'model' => FeatureFlag::class, 'view' => 'system.settings', 'manage' => 'system.settings', 'create' => true, 'delete' => true, 'sort' => ['key' => 'key', 'enabled' => 'enabled'], 'default_sort' => 'key',
                'search' => ['key', 'description'], 'filters' => [],
                'columns' => [['key' => 'key', 'label' => 'Flag'], ['key' => 'enabled', 'label' => 'On', 'type' => 'bool'], ['key' => 'description', 'label' => 'What it does']],
                'fields' => [['name' => 'key', 'label' => 'Key', 'type' => 'text', 'required' => true, 'rules' => ['required', 'regex:/^[a-z0-9][a-z0-9._-]{1,78}$/', 'unique:feature_flags,key,{id}'], 'width' => 'half'],
                    ['name' => 'enabled', 'label' => 'Enabled', 'type' => 'checkbox', 'rules' => ['boolean'], 'width' => 'half'],
                    ['name' => 'description', 'label' => 'Description', 'type' => 'text', 'rules' => ['nullable', 'string', 'max:200'], 'width' => 'full']]],
            'affiliates' => ['label' => 'Affiliates', 'model' => Affiliate::class, 'view' => 'affiliates.manage', 'manage' => 'affiliates.manage', 'create' => false, 'delete' => false, 'sort' => ['code' => 'code', 'status' => 'status', 'created_at' => 'created_at'], 'default_sort' => '-created_at',
                'search' => ['code'], 'filters' => ['status' => ['pending', 'active', 'suspended']],
                'columns' => [['key' => 'code', 'label' => 'Code'], ['key' => 'status', 'label' => 'Status', 'type' => 'status'], ['key' => 'commission_rate_percent', 'label' => 'Commission %'], ['key' => 'currency', 'label' => 'Currency'], ['key' => 'created_at', 'label' => 'Joined', 'type' => 'datetime']],
                'fields' => [['name' => 'status', 'label' => 'Status', 'type' => 'select', 'required' => true, 'options' => $status(['pending', 'active', 'suspended']), 'rules' => ['required', 'in:pending,active,suspended'], 'width' => 'half'],
                    ['name' => 'commission_rate_percent', 'label' => 'Commission rate (%)', 'type' => 'number', 'required' => true, 'rules' => ['required', 'numeric', 'min:0', 'max:50'], 'width' => 'half', 'hint' => 'Applies to commissions created from now on.']]],
            'abuse-reports' => ['label' => 'Abuse reports', 'model' => AbuseReport::class, 'view' => 'security.view', 'manage' => 'security.manage', 'create' => false, 'delete' => false, 'sort' => ['created_at' => 'created_at', 'status' => 'status'], 'default_sort' => '-created_at',
                'search' => ['reporter_email', 'category'], 'filters' => ['status' => ['received', 'investigating', 'actioned', 'dismissed']],
                'columns' => [['key' => 'category', 'label' => 'Category'], ['key' => 'reporter_email', 'label' => 'Reporter'], ['key' => 'status', 'label' => 'Status', 'type' => 'status'], ['key' => 'created_at', 'label' => 'Received', 'type' => 'datetime']],
                'fields' => [['name' => 'status', 'label' => 'Status', 'type' => 'select', 'required' => true, 'options' => $status(['received', 'investigating', 'actioned', 'dismissed']), 'rules' => ['required', 'in:received,investigating,actioned,dismissed'], 'width' => 'half']],
                'readonly' => [['key' => 'description', 'label' => 'Report'], ['key' => 'evidence', 'label' => 'Evidence', 'type' => 'json']]],
        ];
    }
}
