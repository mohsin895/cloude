# Final database ERD

Generated from the migrated PostgreSQL schema by `scripts/docs/generate-erd.sh` on 2026-12-24. Do not edit by hand.

- Tables: 231
- Foreign keys: 397
- Unique constraints/indexes: 398
- Check constraints: 298

## Core commerce and money flow

```mermaid
erDiagram
    organizations ||--o{ domains : "organization_id"
    services ||--o{ domains : "service_id"
    organizations ||--o{ hosting_accounts : "organization_id"
    services ||--o{ hosting_accounts : "service_id"
    invoices ||--o{ invoice_lines : "invoice_id"
    services ||--o{ invoice_lines : "service_id"
    subscriptions ||--o{ invoice_lines : "subscription_id"
    orders ||--o{ invoices : "order_id"
    organizations ||--o{ invoices : "organization_id"
    subscriptions ||--o{ invoices : "subscription_id"
    ledger_transactions ||--o{ ledger_entries : "ledger_transaction_id"
    organizations ||--o{ ledger_entries : "organization_id"
    wallets ||--o{ ledger_entries : "wallet_id"
    organizations ||--o{ ledger_transactions : "organization_id"
    order_items ||--o{ order_item_services : "order_item_id"
    services ||--o{ order_item_services : "service_id"
    orders ||--o{ order_items : "order_id"
    plans ||--o{ order_items : "plan_id"
    services ||--o{ order_items : "service_id"
    organizations ||--o{ orders : "organization_id"
    users ||--o{ orders : "placed_by"
    users ||--o{ organizations : "owner_id"
    invoices ||--o{ payment_allocations : "invoice_id"
    payments ||--o{ payment_allocations : "payment_id"
    invoices ||--o{ payments : "invoice_id"
    orders ||--o{ payments : "order_id"
    organizations ||--o{ payments : "organization_id"
    users ||--o{ payments : "initiated_by"
    services ||--o{ provisioning_jobs : "service_id"
    orders ||--o{ refunds : "order_id"
    payments ||--o{ refunds : "payment_id"
    organizations ||--o{ servers : "organization_id"
    services ||--o{ servers : "service_id"
    organizations ||--o{ services : "organization_id"
    plans ||--o{ services : "plan_id"
    organizations ||--o{ subscriptions : "organization_id"
    plans ||--o{ subscriptions : "plan_id"
    services ||--o{ subscriptions : "service_id"
    organizations ||--o{ wallets : "organization_id"
```

## Every table, its foreign keys and why they exist

| Table | Rows reference | Referenced by |
|---|---|---|
| `abuse_reports` | services, staff_users, tickets | — |
| `ad_conversions` | orders | — |
| `addon_prices` | addons, billing_cycles, currencies | — |
| `addon_product` | addons, products | — |
| `addons` | — | addon_prices, addon_product |
| `addresses` | countries, organizations | — |
| `affiliate_payouts` | affiliates, currencies | commissions |
| `affiliates` | currencies, organizations | affiliate_payouts, commissions, referral_clicks, referrals |
| `ai_assignments` | ai_models | — |
| `ai_conversations` | organizations, staff_users, users | ai_messages, ai_usage |
| `ai_execution_policies` | — | — |
| `ai_feedback` | ai_messages | — |
| `ai_insights` | staff_users | — |
| `ai_limits` | — | — |
| `ai_messages` | ai_conversations | ai_feedback, ai_tool_calls |
| `ai_models` | ai_providers | ai_assignments, ai_usage |
| `ai_prompts` | staff_users | — |
| `ai_providers` | — | ai_models |
| `ai_tool_calls` | ai_messages, organizations | — |
| `ai_usage` | ai_conversations, ai_models, organizations | — |
| `announcements` | — | — |
| `api_request_logs` | organizations | — |
| `approval_policies` | — | — |
| `approval_requests` | organizations, staff_users | quotations |
| `attribution_touches` | campaigns, organizations, users | — |
| `audit_logs` | — | — |
| `billing_cycles` | — | addon_prices, option_prices, organization_price_overrides, plan_prices |
| `billing_entities` | countries | invoice_sequences, invoices |
| `billing_runs` | — | — |
| `cache` | — | — |
| `cache_locks` | — | — |
| `campaigns` | currencies | attribution_touches |
| `canned_responses` | staff_users, support_departments | — |
| `capacity_pools` | locations, staff_users | — |
| `cart_items` | carts, plan_prices, plans | — |
| `carts` | countries, currencies, organizations, users | cart_items, orders |
| `catalog_attributes` | — | plan_attribute_values |
| `chat_conversations` | organizations, staff_users, support_departments, tickets, users | chat_messages, chat_transfers |
| `chat_messages` | chat_conversations, staff_users | ticket_attachments |
| `chat_transfers` | chat_conversations, staff_users, support_departments | — |
| `cms_pages` | staff_users | — |
| `commissions` | affiliate_payouts, affiliates, currencies, invoices, orders, referrals | — |
| `compute_firewalls` | organizations | servers |
| `compute_operation_logs` | compute_operations, provider_accounts | — |
| `compute_operations` | provider_accounts, servers | compute_operation_logs, server_events |
| `compute_profiles` | locations, plans, provider_accounts | servers |
| `compute_secrets` | servers | — |
| `compute_snapshots` | servers | — |
| `compute_ssh_key_refs` | compute_ssh_keys, provider_accounts | — |
| `compute_ssh_keys` | organizations | compute_ssh_key_refs, server_ssh_keys |
| `compute_usage_samples` | servers | — |
| `configurable_option_values` | configurable_options | option_prices |
| `configurable_options` | products | configurable_option_values |
| `countries` | currencies | addresses, billing_entities, carts, domain_contacts, locations, orders, organizations, tax_rates, users |
| `coupon_redemptions` | coupons, currencies, orders, organizations | — |
| `coupons` | currencies | coupon_redemptions, orders |
| `credit_notes` | currencies, invoices, organizations, refunds, staff_users | — |
| `currencies` | — | addon_prices, affiliate_payouts, affiliates, campaigns, carts, commissions, countries, coupon_redemptions, coupons, credit_notes, exchange_rates, invoice_lines, invoices, ledger_accounts, ledger_entries, ledger_transactions, metered_prices, option_prices, order_items, orders, organization_price_overrides, organizations, payment_allocations, payments, plan_prices, pricing_regions, quote_requests, reconciliation_items, recurring_invoice_templates, refunds, sandbox_payment_sessions, subscriptions, tld_prices, wallets |
| `customer_notes` | organizations, staff_users | — |
| `customer_profiles` | users | — |
| `daily_metrics` | — | — |
| `data_export_requests` | users | — |
| `dns_records` | dns_zones | — |
| `dns_zones` | domains, organizations, provider_accounts | dns_records |
| `domain_batches` | organizations | domain_operations |
| `domain_contacts` | countries, domains | — |
| `domain_operation_logs` | domain_operations, provider_accounts | — |
| `domain_operations` | domain_batches, domains, organizations, provider_accounts | domain_operation_logs |
| `domain_reminders` | domains | — |
| `domain_webhook_events` | provider_accounts | — |
| `domains` | organizations, provider_accounts, services, tlds | dns_zones, domain_contacts, domain_operations, domain_reminders |
| `email_packages` | plans | — |
| `enterprise_accounts` | organizations, staff_users | — |
| `exchange_rates` | currencies, staff_users | — |
| `failed_jobs` | — | — |
| `faqs` | — | — |
| `feature_flags` | — | — |
| `gateway_webhook_events` | payment_gateways, payments | — |
| `gpu_allocations` | gpu_models, servers | — |
| `gpu_devices` | gpu_models, provider_accounts, servers | — |
| `gpu_models` | — | gpu_allocations, gpu_devices, gpu_usage_samples |
| `gpu_usage_samples` | gpu_models, servers | — |
| `hosting_accounts` | hosting_accounts, hosting_packages, hosting_servers, organizations, services | hosting_migrations, hosting_operations |
| `hosting_migrations` | hosting_accounts, hosting_servers, staff_users | — |
| `hosting_operation_logs` | hosting_operations, hosting_servers | — |
| `hosting_operations` | hosting_accounts, hosting_servers | hosting_operation_logs |
| `hosting_packages` | plans | hosting_accounts |
| `hosting_servers` | locations | hosting_accounts, hosting_migrations, hosting_operation_logs, hosting_operations, hosting_webhook_events |
| `hosting_webhook_events` | hosting_servers | — |
| `idempotency_keys` | — | — |
| `integration_alerts` | integration_connections, staff_users, webhook_endpoints | — |
| `integration_connections` | integration_providers, staff_users | integration_alerts, integration_health_checks, integration_logs |
| `integration_health_checks` | integration_connections | — |
| `integration_logs` | integration_connections, integration_providers | — |
| `integration_providers` | — | integration_connections, integration_logs |
| `invoice_lines` | currencies, invoices, services, subscriptions | — |
| `invoice_reminders` | invoices | — |
| `invoice_sequences` | billing_entities | — |
| `invoices` | billing_entities, currencies, orders, organizations, recurring_invoice_templates, staff_users, subscriptions | commissions, credit_notes, invoice_lines, invoice_reminders, payment_allocations, payments, quotations, usage_records |
| `ip_blocks` | staff_users | — |
| `job_batches` | — | — |
| `jobs` | — | — |
| `kb_articles` | kb_categories | kb_feedback |
| `kb_categories` | — | kb_articles |
| `kb_feedback` | kb_articles | — |
| `kyc_submissions` | organizations, staff_users, users | — |
| `leads` | staff_users, tickets | — |
| `ledger_accounts` | currencies | ledger_entries |
| `ledger_entries` | currencies, ledger_accounts, ledger_transactions, organizations, wallets | — |
| `ledger_transactions` | currencies, ledger_transactions, organizations | ledger_entries |
| `locations` | countries | capacity_pools, compute_profiles, hosting_servers, order_items, plan_locations, plan_provider_mappings, provider_account_location, servers, services |
| `login_attempts` | — | — |
| `mail_aliases` | mail_domains | — |
| `mail_domains` | organizations, provider_accounts, services | mail_aliases, mail_operations, mailboxes |
| `mail_migrations` | mailboxes, organizations | — |
| `mail_operation_logs` | mail_operations, provider_accounts | — |
| `mail_operations` | mail_domains, mailboxes, organizations, provider_accounts | mail_operation_logs |
| `mail_queue_samples` | provider_accounts | — |
| `mail_suppressions` | provider_accounts | — |
| `mailboxes` | mail_domains | mail_migrations, mail_operations |
| `media_assets` | staff_users | — |
| `metered_prices` | currencies, plans | — |
| `mfa_recovery_codes` | — | — |
| `migrations` | — | — |
| `newsletter_subscriptions` | — | — |
| `notification_deliveries` | organizations | — |
| `notification_preferences` | — | — |
| `notification_templates` | — | — |
| `notifications` | — | — |
| `oauth_authorization_codes` | oauth_clients, organizations, users | — |
| `oauth_clients` | organizations, users | oauth_authorization_codes, oauth_refresh_tokens |
| `oauth_refresh_tokens` | oauth_clients, organizations, users | — |
| `option_prices` | billing_cycles, configurable_option_values, currencies | — |
| `order_events` | orders | — |
| `order_item_services` | order_items, services | — |
| `order_items` | currencies, locations, orders, plan_prices, plans, services | order_item_services |
| `order_status_history` | orders | — |
| `orders` | carts, countries, coupons, currencies, organizations, staff_users, users | ad_conversions, commissions, coupon_redemptions, invoices, order_events, order_items, order_status_history, payments, referrals, refunds |
| `organization_domains` | organizations | — |
| `organization_invitations` | organizations, roles, users | — |
| `organization_members` | organizations, roles, users | — |
| `organization_price_overrides` | billing_cycles, currencies, organizations, plans, staff_users | — |
| `organization_sso_connections` | organizations, roles | — |
| `organizations` | countries, currencies, organizations, users | addresses, affiliates, ai_conversations, ai_tool_calls, ai_usage, api_request_logs, approval_requests, attribution_touches, carts, chat_conversations, compute_firewalls, compute_ssh_keys, coupon_redemptions, credit_notes, customer_notes, dns_zones, domain_batches, domain_operations, domains, enterprise_accounts, hosting_accounts, invoices, kyc_submissions, ledger_entries, ledger_transactions, mail_domains, mail_migrations, mail_operations, notification_deliveries, oauth_authorization_codes, oauth_clients, oauth_refresh_tokens, orders, organization_domains, organization_invitations, organization_members, organization_price_overrides, organization_sso_connections, payments, personal_access_tokens, quotations, quote_requests, recurring_invoice_templates, referrals, reseller_accounts, reseller_customers, servers, services, subscriptions, testimonials, tickets, transactional_messages, usage_records, wallets, webhook_endpoints |
| `os_templates` | provider_accounts | servers |
| `outbox_events` | — | — |
| `password_reset_tokens` | — | — |
| `payment_allocations` | currencies, invoices, payments | — |
| `payment_gateways` | — | gateway_webhook_events, payments, reconciliation_runs |
| `payments` | currencies, invoices, orders, organizations, payment_gateways, staff_users, users | gateway_webhook_events, payment_allocations, reconciliation_items, refunds, sandbox_payment_sessions |
| `permission_role` | permissions, roles | — |
| `permissions` | — | permission_role |
| `personal_access_tokens` | organizations, user_devices | — |
| `plan_attribute_values` | catalog_attributes, plans | — |
| `plan_locations` | locations, plans | — |
| `plan_prices` | billing_cycles, currencies, plans, pricing_regions | cart_items, order_items, subscriptions |
| `plan_provider_mappings` | locations, plans, provider_accounts | — |
| `plan_resource_requirements` | plans | — |
| `plans` | products | cart_items, compute_profiles, email_packages, hosting_packages, metered_prices, order_items, organization_price_overrides, plan_attribute_values, plan_locations, plan_prices, plan_provider_mappings, plan_resource_requirements, quotation_lines, quote_requests, services, subscriptions |
| `post_categories` | — | posts |
| `posts` | post_categories | — |
| `pricing_regions` | currencies | plan_prices |
| `product_groups` | — | products |
| `products` | product_groups | addon_product, configurable_options, plans, quote_requests, services |
| `provider_account_location` | locations, provider_accounts | — |
| `provider_accounts` | providers | compute_operation_logs, compute_operations, compute_profiles, compute_ssh_key_refs, dns_zones, domain_operation_logs, domain_operations, domain_webhook_events, domains, gpu_devices, mail_domains, mail_operation_logs, mail_operations, mail_queue_samples, mail_suppressions, os_templates, plan_provider_mappings, provider_account_location, servers, services, tlds, transactional_domains, transactional_events, transactional_messages |
| `providers` | — | provider_accounts |
| `provisioning_jobs` | services | — |
| `push_devices` | users | — |
| `quotation_lines` | plans, quotations | — |
| `quotations` | approval_requests, invoices, organizations, quote_requests, staff_users | quotation_lines |
| `quote_requests` | currencies, organizations, plans, products, staff_users, users | quotations |
| `reconciliation_items` | currencies, payments, reconciliation_runs, staff_users | — |
| `reconciliation_runs` | payment_gateways, staff_users | reconciliation_items |
| `recurring_invoice_templates` | currencies, organizations, staff_users | invoices |
| `redirects` | — | — |
| `referral_clicks` | affiliates | — |
| `referrals` | affiliates, orders, organizations | commissions |
| `refunds` | currencies, orders, payments, staff_users | credit_notes |
| `report_exports` | staff_users | — |
| `reseller_accounts` | organizations | reseller_customers |
| `reseller_customers` | organizations, reseller_accounts | — |
| `roles` | — | organization_invitations, organization_members, organization_sso_connections, permission_role, staff_role |
| `sandbox_payment_sessions` | currencies, payments | — |
| `security_events` | — | — |
| `server_events` | compute_operations, servers | — |
| `server_ip_addresses` | servers | — |
| `server_ssh_keys` | compute_ssh_keys, servers | — |
| `servers` | compute_firewalls, compute_profiles, locations, organizations, os_templates, provider_accounts, services | compute_operations, compute_secrets, compute_snapshots, compute_usage_samples, gpu_allocations, gpu_devices, gpu_usage_samples, server_events, server_ip_addresses, server_ssh_keys |
| `services` | locations, organizations, plans, products, provider_accounts | abuse_reports, domains, hosting_accounts, invoice_lines, mail_domains, order_item_services, order_items, provisioning_jobs, servers, subscriptions, tickets, usage_samples, usage_samples_default |
| `sessions` | — | — |
| `settings` | staff_users | — |
| `sla_policies` | — | tickets |
| `social_accounts` | users | — |
| `staff_password_reset_tokens` | — | — |
| `staff_presence` | staff_users | — |
| `staff_role` | roles, staff_users | — |
| `staff_users` | — | abuse_reports, ai_conversations, ai_insights, ai_prompts, approval_requests, canned_responses, capacity_pools, chat_conversations, chat_messages, chat_transfers, cms_pages, credit_notes, customer_notes, enterprise_accounts, exchange_rates, hosting_migrations, integration_alerts, integration_connections, invoices, ip_blocks, kyc_submissions, leads, media_assets, orders, organization_price_overrides, payments, quotations, quote_requests, reconciliation_items, reconciliation_runs, recurring_invoice_templates, refunds, report_exports, settings, staff_presence, staff_role, status_incident_updates, status_incidents, support_department_staff, tickets |
| `status_components` | — | status_incident_components |
| `status_incident_components` | status_components, status_incidents | — |
| `status_incident_updates` | staff_users, status_incidents | — |
| `status_incidents` | staff_users | status_incident_components, status_incident_updates |
| `status_subscribers` | — | — |
| `subscription_events` | subscriptions | — |
| `subscription_schedules` | subscriptions | — |
| `subscriptions` | currencies, organizations, plan_prices, plans, services | invoice_lines, invoices, subscription_events, subscription_schedules, usage_records |
| `support_categories` | support_departments | tickets |
| `support_department_staff` | staff_users, support_departments | — |
| `support_departments` | — | canned_responses, chat_conversations, chat_transfers, support_categories, support_department_staff, tickets |
| `support_spam_rules` | — | — |
| `tax_rates` | countries | — |
| `testimonials` | organizations | — |
| `ticket_attachments` | chat_messages, ticket_messages | — |
| `ticket_events` | tickets | — |
| `ticket_messages` | tickets | ticket_attachments |
| `ticket_surveys` | tickets | — |
| `tickets` | organizations, services, sla_policies, staff_users, support_categories, support_departments, users | abuse_reports, chat_conversations, leads, ticket_events, ticket_messages, ticket_surveys |
| `tld_prices` | currencies, tlds | — |
| `tlds` | provider_accounts | domains, tld_prices |
| `transactional_domains` | provider_accounts | — |
| `transactional_events` | provider_accounts | — |
| `transactional_messages` | organizations, provider_accounts | — |
| `usage_records` | invoices, organizations, subscriptions | — |
| `usage_samples_default` | services | — |
| `user_devices` | — | personal_access_tokens |
| `users` | countries | ai_conversations, attribution_touches, carts, chat_conversations, customer_profiles, data_export_requests, kyc_submissions, oauth_authorization_codes, oauth_clients, oauth_refresh_tokens, orders, organization_invitations, organization_members, organizations, payments, push_devices, quote_requests, social_accounts, tickets, whatsapp_opt_ins |
| `wallets` | currencies, organizations | ledger_entries |
| `webhook_deliveries` | webhook_endpoints | — |
| `webhook_endpoints` | organizations | integration_alerts, webhook_deliveries |
| `whatsapp_opt_ins` | users | — |

## Protection against deletion and change

| Table | Guard |
|---|---|
| `attribution_touches` | attribution_touches_append_only_row |
| `audit_logs` | audit_logs_append_only_row |
| `compute_operation_logs` | compute_operation_logs_append_only_row |
| `credit_notes` | credit_notes_append_only_row |
| `domain_operation_logs` | domain_operation_logs_append_only_row |
| `hosting_operation_logs` | hosting_operation_logs_append_only_row |
| `invoice_lines` | invoice_lines_immutable |
| `invoices` | invoices_immutable |
| `ledger_entries` | ledger_entries_append_only_row, ledger_entries_balanced |
| `ledger_transactions` | ledger_transactions_append_only_row |
| `login_attempts` | login_attempts_append_only_row |
| `mail_operation_logs` | mail_operation_logs_append_only_row |
| `order_events` | order_events_append_only_row |
| `order_items` | order_items_no_delete |
| `order_status_history` | order_status_history_append_only_row |
| `orders` | orders_no_delete |
| `payments` | payments_no_delete |
| `referral_clicks` | referral_clicks_append_only_row |
| `refunds` | refunds_no_delete |
| `security_events` | security_events_append_only_row |
| `server_events` | server_events_append_only_row |
| `servers` | servers_fill_org |
| `subscription_events` | subscription_events_append_only_row |
| `subscriptions` | subscriptions_no_delete |
| `usage_records` | usage_records_guard |
