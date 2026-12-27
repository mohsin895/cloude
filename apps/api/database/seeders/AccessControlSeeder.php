<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Identity\Models\Permission;
use App\Modules\Identity\Models\Role;
use Illuminate\Database\Seeder;

/** Permissions are code-defined; roles are a starting point that administrators may extend. */
class AccessControlSeeder extends Seeder
{
    /** @var array<string, string> name => description */
    public const PERMISSIONS = [
        'customers.view' => 'View customers and organisations',
        'customers.manage' => 'Edit customers, notes and KYC decisions',
        'catalog.view' => 'View products, plans and prices',
        'catalog.manage' => 'Create and change products and plans',
        'pricing.manage' => 'Change prices, tax rates and coupons',
        'capacity.manage' => 'Record capacity pools and plan availability',
        'quotes.manage' => 'Respond to custom quote requests',
        'orders.view' => 'View orders',
        'orders.manage' => 'Review, cancel and approve orders',
        'billing.view' => 'View invoices, credit notes and ledger',
        'billing.manage' => 'Issue invoices and credit notes',
        'payments.view' => 'View payments and reconciliation',
        'payments.verify' => 'Confirm or reject bank transfers and clear payment reviews',
        'billing.export' => 'Download accounting exports (journal, registers, tax)',
        'refunds.request' => 'Request refunds',
        'refunds.approve' => 'Approve refunds (four-eyes: not the requester)',
        'wallets.adjust' => 'Post manual wallet adjustments',
        'services.view' => 'View services and provisioning jobs',
        'services.manage' => 'Suspend, unsuspend and terminate services',
        'compute.manage' => 'Manage VPS, VDS, GPU and dedicated server providers, profiles, servers and GPU inventory',
        'hosting.manage' => 'Manage control panel servers, credentials and hosting packages',
        'providers.manage' => 'Manage provider accounts and credentials',
        'domains.manage' => 'Manage TLDs, prices and domains',
        'support.view' => 'View tickets',
        'support.reply' => 'Reply to and assign tickets',
        'support.manage' => 'Configure departments, categories, SLA policies, canned responses and spam rules',
        'chat.agent' => 'Answer live chat conversations',
        'status.manage' => 'Publish incidents, maintenance and status page components',
        'notifications.manage' => 'See the notification delivery log and channel status, and edit notification copy',
        'cms.manage' => 'Edit pages, posts, knowledge base, FAQs and testimonials',
        'marketing.manage' => 'Manage leads and campaigns',
        'affiliates.manage' => 'Manage affiliates, commissions and payouts',
        'analytics.view' => 'View reports and analytics',
        'reports.export' => 'Download report exports (CSV)',
        'approvals.view' => 'See the approval queue; deciding needs the permission set on the policy',
        'resellers.manage' => 'Manage reseller accounts, tiers and discounts',
        'integrations.view' => 'View integrations, their health, logs and alerts',
        'integrations.manage' => 'Add, test, enable and disable integrations; change credentials and webhook endpoints',
        'developer.view' => 'View developer platform usage, API logs and OAuth clients across customers',
        'ai.tools.approve' => 'Approve actions proposed by the AI assistant',
        'ai.use' => 'Use the AI assistant and its read-only insights',
        'ai.view' => 'View AI usage, cost and audit trails',
        'ai.manage' => 'Configure AI providers, models, prompts, limits and execution policies',
        'security.view' => 'View security events and login attempts',
        'security.manage' => 'Block IPs and handle abuse reports',
        'audit.view' => 'View the audit log',
        'staff.manage' => 'Create staff accounts and assign roles',
        'system.settings' => 'Change site settings and feature flags',
        'system.horizon' => 'Open the queue dashboard',
    ];

    /** @var array<string, array{name:string, permissions: list<string>|'*'}> */
    private const STAFF_ROLES = [
        'super-admin' => ['name' => 'Super administrator', 'permissions' => '*'],
        'billing' => ['name' => 'Billing', 'permissions' => ['ai.use', 'customers.view', 'orders.view', 'orders.manage', 'billing.view', 'billing.manage', 'billing.export', 'payments.view', 'payments.verify', 'refunds.request', 'refunds.approve', 'wallets.adjust', 'analytics.view', 'reports.export', 'approvals.view', 'services.view', 'support.view', 'support.reply']],
        'support' => ['name' => 'Support', 'permissions' => ['ai.use', 'customers.view', 'orders.view', 'billing.view', 'services.view', 'services.manage', 'support.view', 'support.reply', 'chat.agent', 'status.manage', 'refunds.request', 'domains.manage']],
        'product-manager' => ['name' => 'Product manager', 'permissions' => ['catalog.view', 'catalog.manage', 'pricing.manage', 'capacity.manage', 'quotes.manage', 'customers.view', 'approvals.view']],
        'content' => ['name' => 'Content editor', 'permissions' => ['catalog.view', 'cms.manage', 'marketing.manage']],
        'read-only' => ['name' => 'Read-only', 'permissions' => ['integrations.view', 'customers.view', 'catalog.view', 'orders.view', 'billing.view', 'payments.view', 'services.view', 'support.view', 'analytics.view']],
    ];

    /** Organisation roles for customer team members (enforced by organisation policies). */
    private const CUSTOMER_ROLES = [
        'owner' => 'Owner',
        'admin' => 'Administrator',
        'billing' => 'Billing contact',
        'technical' => 'Technical contact',
    ];

    public function run(): void
    {
        foreach (self::PERMISSIONS as $name => $description) {
            Permission::query()->updateOrCreate(['name' => $name], ['module' => explode('.', $name)[0], 'description' => $description]);
        }
        $all = Permission::query()->pluck('id', 'name');

        foreach (self::STAFF_ROLES as $slug => $def) {
            $role = Role::query()->updateOrCreate(['guard' => 'staff', 'slug' => $slug], ['name' => $def['name'], 'is_system' => true]);
            $ids = $def['permissions'] === '*' ? $all->values()->all() : $all->only($def['permissions'])->values()->all();
            $role->permissions()->syncWithoutDetaching($ids);
        }
        foreach (self::CUSTOMER_ROLES as $slug => $name) {
            Role::query()->updateOrCreate(['guard' => 'customer', 'slug' => $slug], ['name' => $name, 'is_system' => true]);
        }
    }
}
