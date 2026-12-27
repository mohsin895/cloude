<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 18: PostgreSQL does not index foreign-key columns by itself. Without an index every join from a parent to its children and every
 * parent delete/update must scan the child table. This adds a btree index for each foreign key that has no index starting with that column.
 *
 * Deliberately NOT indexed (documented in docs/security/performance-report.md): currency / country / billing-cycle code lookups (a few dozen
 * parent rows, never filtered by), "who did it" pointers (created_by, approved_by, ...) that are only read as labels, and small link tables.
 * On a large live table build with CREATE INDEX CONCURRENTLY instead (it cannot run inside this transaction).
 */
return new class extends Migration
{
    /** @var list<array{0: string, 1: string}> */
    private const INDEXES = [
        ['abuse_reports', 'service_id'],
        ['abuse_reports', 'ticket_id'],
        ['addresses', 'organization_id'],
        ['affiliate_payouts', 'affiliate_id'],
        ['ai_assignments', 'model_id'],
        ['ai_conversations', 'organization_id'],
        ['ai_conversations', 'user_id'],
        ['ai_feedback', 'ai_message_id'],
        ['ai_messages', 'ai_conversation_id'],
        ['ai_tool_calls', 'ai_message_id'],
        ['ai_tool_calls', 'organization_id'],
        ['ai_usage', 'conversation_id'],
        ['ai_usage', 'model_id'],
        ['approval_requests', 'organization_id'],
        ['attribution_touches', 'campaign_id'],
        ['attribution_touches', 'organization_id'],
        ['attribution_touches', 'user_id'],
        ['canned_responses', 'department_id'],
        ['cart_items', 'cart_id'],
        ['cart_items', 'plan_id'],
        ['cart_items', 'plan_price_id'],
        ['carts', 'organization_id'],
        ['carts', 'user_id'],
        ['chat_conversations', 'department_id'],
        ['chat_conversations', 'organization_id'],
        ['chat_conversations', 'ticket_id'],
        ['chat_transfers', 'conversation_id'],
        ['chat_transfers', 'to_department_id'],
        ['commissions', 'affiliate_payout_id'],
        ['commissions', 'invoice_id'],
        ['commissions', 'order_id'],
        ['compute_operation_logs', 'provider_account_id'],
        ['compute_operations', 'provider_account_id'],
        ['compute_profiles', 'location_id'],
        ['compute_profiles', 'provider_account_id'],
        ['compute_ssh_key_refs', 'provider_account_id'],
        ['coupon_redemptions', 'order_id'],
        ['coupon_redemptions', 'organization_id'],
        ['credit_notes', 'invoice_id'],
        ['credit_notes', 'organization_id'],
        ['customer_notes', 'organization_id'],
        ['data_export_requests', 'user_id'],
        ['dns_records', 'dns_zone_id'],
        ['dns_zones', 'domain_id'],
        ['dns_zones', 'organization_id'],
        ['dns_zones', 'provider_account_id'],
        ['domain_batches', 'organization_id'],
        ['domain_operation_logs', 'provider_account_id'],
        ['domain_operations', 'batch_id'],
        ['domain_operations', 'organization_id'],
        ['domain_operations', 'registrar_account_id'],
        ['domains', 'organization_id'],
        ['domains', 'registrar_account_id'],
        ['domains', 'tld_id'],
        ['gateway_webhook_events', 'payment_id'],
        ['gpu_allocations', 'gpu_model_id'],
        ['gpu_devices', 'server_id'],
        ['gpu_usage_samples', 'gpu_model_id'],
        ['hosting_accounts', 'hosting_package_id'],
        ['hosting_accounts', 'organization_id'],
        ['hosting_accounts', 'parent_account_id'],
        ['hosting_migrations', 'from_server_id'],
        ['hosting_migrations', 'target_account_id'],
        ['hosting_migrations', 'to_server_id'],
        ['hosting_operation_logs', 'hosting_operation_id'],
        ['hosting_operations', 'hosting_server_id'],
        ['hosting_servers', 'location_id'],
        ['integration_alerts', 'connection_id'],
        ['integration_connections', 'provider_id'],
        ['integration_logs', 'provider_id'],
        ['invoice_lines', 'invoice_id'],
        ['invoice_lines', 'service_id'],
        ['invoice_lines', 'subscription_id'],
        ['invoices', 'billing_entity_id'],
        ['invoices', 'order_id'],
        ['invoices', 'recurring_template_id'],
        ['invoices', 'subscription_id'],
        ['kb_articles', 'kb_category_id'],
        ['kyc_submissions', 'organization_id'],
        ['leads', 'ticket_id'],
        ['ledger_entries', 'ledger_transaction_id'],
        ['ledger_entries', 'wallet_id'],
        ['ledger_transactions', 'organization_id'],
        ['mail_domains', 'organization_id'],
        ['mail_domains', 'provider_account_id'],
        ['mail_domains', 'service_id'],
        ['mail_migrations', 'organization_id'],
        ['mail_operation_logs', 'provider_account_id'],
        ['mail_operations', 'organization_id'],
        ['mail_operations', 'provider_account_id'],
        ['mail_suppressions', 'provider_account_id'],
        ['notification_deliveries', 'organization_id'],
        ['oauth_authorization_codes', 'client_id'],
        ['oauth_authorization_codes', 'organization_id'],
        ['oauth_authorization_codes', 'user_id'],
        ['oauth_clients', 'organization_id'],
        ['oauth_refresh_tokens', 'client_id'],
        ['oauth_refresh_tokens', 'organization_id'],
        ['oauth_refresh_tokens', 'user_id'],
        ['order_items', 'location_id'],
        ['order_items', 'plan_id'],
        ['order_items', 'plan_price_id'],
        ['order_items', 'service_id'],
        ['order_status_history', 'order_id'],
        ['orders', 'cart_id'],
        ['orders', 'coupon_id'],
        ['organization_domains', 'organization_id'],
        ['organization_invitations', 'role_id'],
        ['organization_members', 'role_id'],
        ['organization_members', 'user_id'],
        ['organization_price_overrides', 'plan_id'],
        ['organization_sso_connections', 'default_role_id'],
        ['organizations', 'owner_id'],
        ['organizations', 'parent_id'],
        ['payment_allocations', 'invoice_id'],
        ['personal_access_tokens', 'organization_id'],
        ['personal_access_tokens', 'user_device_id'],
        ['plan_attribute_values', 'catalog_attribute_id'],
        ['plan_prices', 'pricing_region_id'],
        ['plan_provider_mappings', 'location_id'],
        ['plan_provider_mappings', 'provider_account_id'],
        ['posts', 'post_category_id'],
        ['products', 'product_group_id'],
        ['provider_accounts', 'provider_id'],
        ['provisioning_jobs', 'service_id'],
        ['push_devices', 'user_id'],
        ['quotation_lines', 'plan_id'],
        ['quotation_lines', 'quotation_id'],
        ['quotations', 'approval_request_id'],
        ['quotations', 'invoice_id'],
        ['quotations', 'quote_request_id'],
        ['quote_requests', 'organization_id'],
        ['quote_requests', 'plan_id'],
        ['quote_requests', 'product_id'],
        ['quote_requests', 'user_id'],
        ['reconciliation_items', 'payment_id'],
        ['reconciliation_items', 'reconciliation_run_id'],
        ['recurring_invoice_templates', 'organization_id'],
        ['referral_clicks', 'affiliate_id'],
        ['referrals', 'affiliate_id'],
        ['referrals', 'first_order_id'],
        ['refunds', 'order_id'],
        ['refunds', 'payment_id'],
        ['reseller_customers', 'reseller_account_id'],
        ['sandbox_payment_sessions', 'payment_id'],
        ['server_events', 'compute_operation_id'],
        ['server_ip_addresses', 'server_id'],
        ['server_ssh_keys', 'ssh_key_id'],
        ['servers', 'compute_profile_id'],
        ['servers', 'firewall_id'],
        ['servers', 'location_id'],
        ['servers', 'organization_id'],
        ['servers', 'os_template_id'],
        ['services', 'location_id'],
        ['services', 'mail_account_id'],
        ['services', 'plan_id'],
        ['services', 'product_id'],
        ['services', 'provider_account_id'],
        ['status_incident_components', 'component_id'],
        ['subscription_events', 'subscription_id'],
        ['subscriptions', 'organization_id'],
        ['subscriptions', 'plan_id'],
        ['subscriptions', 'plan_price_id'],
        ['support_categories', 'department_id'],
        ['testimonials', 'organization_id'],
        ['ticket_attachments', 'chat_message_id'],
        ['ticket_attachments', 'ticket_message_id'],
        ['ticket_messages', 'ticket_id'],
        ['tickets', 'category_id'],
        ['tickets', 'department_id'],
        ['tickets', 'service_id'],
        ['tickets', 'sla_policy_id'],
        ['tlds', 'registrar_account_id'],
        ['transactional_messages', 'organization_id'],
        ['usage_records', 'invoice_id'],
        ['usage_records', 'organization_id'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as [$table, $column]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }
            DB::statement(sprintf('create index if not exists %s on %s (%s)', $this->name($table, $column), '"'.$table.'"', '"'.$column.'"'));
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as [$table, $column]) {
            DB::statement(sprintf('drop index if exists %s', $this->name($table, $column)));
        }
    }

    private function name(string $table, string $column): string
    {
        $n = "fk_{$table}_{$column}";

        return '"'.(strlen($n) > 63 ? substr($n, 0, 54).'_'.substr(md5($n), 0, 8) : $n).'"';
    }
};
