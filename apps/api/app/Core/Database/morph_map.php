<?php

declare(strict_types=1);
use App\Core\Audit\AuditLog;
use App\Core\Outbox\OutboxEvent;
use App\Modules\Administration\Models\Announcement;
use App\Modules\Administration\Models\DataExportRequest;
use App\Modules\Administration\Models\FeatureFlag;
use App\Modules\Administration\Models\NotificationTemplate;
use App\Modules\Administration\Models\Setting;
use App\Modules\Affiliates\Models\Affiliate;
use App\Modules\Affiliates\Models\AffiliatePayout;
use App\Modules\Affiliates\Models\Commission;
use App\Modules\Affiliates\Models\Referral;
use App\Modules\Affiliates\Models\ReferralClick;
use App\Modules\Ai\Models\AiConversation;
use App\Modules\Ai\Models\AiFeedback;
use App\Modules\Ai\Models\AiMessage;
use App\Modules\Ai\Models\AiProvider;
use App\Modules\Ai\Models\AiToolCall;
use App\Modules\Analytics\Models\DailyMetric;
use App\Modules\Billing\Models\BillingEntity;
use App\Modules\Billing\Models\BillingRun;
use App\Modules\Billing\Models\CreditNote;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Billing\Models\InvoiceReminder;
use App\Modules\Billing\Models\InvoiceSequence;
use App\Modules\Billing\Models\LedgerAccount;
use App\Modules\Billing\Models\LedgerEntry;
use App\Modules\Billing\Models\LedgerTransaction;
use App\Modules\Billing\Models\MeteredPrice;
use App\Modules\Billing\Models\RecurringInvoiceTemplate;
use App\Modules\Billing\Models\UsageRecord;
use App\Modules\Catalog\Models\Addon;
use App\Modules\Catalog\Models\AddonPrice;
use App\Modules\Catalog\Models\CatalogAttribute;
use App\Modules\Catalog\Models\ConfigurableOption;
use App\Modules\Catalog\Models\ConfigurableOptionValue;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\PlanAttributeValue;
use App\Modules\Catalog\Models\PlanLocation;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductGroup;
use App\Modules\Catalog\Models\QuoteRequest;
use App\Modules\Cms\Models\CmsPage;
use App\Modules\Cms\Models\Faq;
use App\Modules\Cms\Models\KbArticle;
use App\Modules\Cms\Models\KbCategory;
use App\Modules\Cms\Models\MediaAsset;
use App\Modules\Cms\Models\Post;
use App\Modules\Cms\Models\PostCategory;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\Testimonial;
use App\Modules\Companies\Models\Organization;
use App\Modules\Companies\Models\OrganizationDomain;
use App\Modules\Companies\Models\OrganizationInvitation;
use App\Modules\Companies\Models\OrganizationMember;
use App\Modules\Companies\Models\OrganizationSsoConnection;
use App\Modules\Compute\Models\ComputeFirewall;
use App\Modules\Compute\Models\ComputeOperation;
use App\Modules\Compute\Models\ComputeProfile;
use App\Modules\Compute\Models\ComputeSnapshot;
use App\Modules\Compute\Models\ComputeSshKey;
use App\Modules\Compute\Models\GpuDevice;
use App\Modules\Customers\Models\Address;
use App\Modules\Customers\Models\CustomerNote;
use App\Modules\Customers\Models\CustomerProfile;
use App\Modules\Customers\Models\KycSubmission;
use App\Modules\Domains\Models\DnsRecord;
use App\Modules\Domains\Models\DnsZone;
use App\Modules\Domains\Models\Domain;
use App\Modules\Domains\Models\DomainContact;
use App\Modules\Domains\Models\Tld;
use App\Modules\Domains\Models\TldPrice;
use App\Modules\EmailServices\Models\MailAlias;
use App\Modules\EmailServices\Models\Mailbox;
use App\Modules\EmailServices\Models\MailDomain;
use App\Modules\Gpu\Models\GpuAllocation;
use App\Modules\Gpu\Models\GpuModel;
use App\Modules\Hosting\Models\HostingAccount;
use App\Modules\Hosting\Models\HostingMigration;
use App\Modules\Hosting\Models\HostingOperation;
use App\Modules\Hosting\Models\HostingPackage;
use App\Modules\Hosting\Models\HostingServer;
use App\Modules\Hosting\Models\HostingWebhookEvent;
use App\Modules\Identity\Models\MfaRecoveryCode;
use App\Modules\Identity\Models\Permission;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\SocialAccount;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserDevice;
use App\Modules\Integrations\Models\ApiRequestLog;
use App\Modules\Integrations\Models\IntegrationAlert;
use App\Modules\Integrations\Models\IntegrationConnection;
use App\Modules\Integrations\Models\IntegrationHealthCheck;
use App\Modules\Integrations\Models\IntegrationLog;
use App\Modules\Integrations\Models\IntegrationProvider;
use App\Modules\Integrations\Models\OauthAuthorizationCode;
use App\Modules\Integrations\Models\OauthClient;
use App\Modules\Integrations\Models\OauthRefreshToken;
use App\Modules\Integrations\Models\WebhookDelivery;
use App\Modules\Integrations\Models\WebhookEndpoint;
use App\Modules\Management\Models\ApprovalPolicy;
use App\Modules\Management\Models\ApprovalRequest;
use App\Modules\Management\Models\EnterpriseAccount;
use App\Modules\Management\Models\Quotation;
use App\Modules\Management\Models\QuotationLine;
use App\Modules\Management\Models\ReportExport;
use App\Modules\Management\Models\ResellerAccount;
use App\Modules\Management\Models\ResellerCustomer;
use App\Modules\Marketing\Models\AttributionTouch;
use App\Modules\Marketing\Models\Campaign;
use App\Modules\Marketing\Models\Lead;
use App\Modules\Marketing\Models\NewsletterSubscription;
use App\Modules\Notifications\Models\NotificationDelivery;
use App\Modules\Notifications\Models\NotificationPreference;
use App\Modules\Notifications\Models\PushDevice;
use App\Modules\Notifications\Models\WhatsappOptIn;
use App\Modules\Orders\Models\Cart;
use App\Modules\Orders\Models\CartItem;
use App\Modules\Orders\Models\CouponRedemption;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Models\OrderStatusHistory;
use App\Modules\Payments\Models\GatewayWebhookEvent;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentAllocation;
use App\Modules\Payments\Models\PaymentGateway;
use App\Modules\Payments\Models\ReconciliationItem;
use App\Modules\Payments\Models\ReconciliationRun;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\SandboxPaymentSession;
use App\Modules\Pricing\Models\BillingCycle;
use App\Modules\Pricing\Models\Coupon;
use App\Modules\Pricing\Models\ExchangeRate;
use App\Modules\Pricing\Models\OptionPrice;
use App\Modules\Pricing\Models\OrganizationPriceOverride;
use App\Modules\Pricing\Models\PlanPrice;
use App\Modules\Pricing\Models\PricingRegion;
use App\Modules\Pricing\Models\TaxRate;
use App\Modules\Providers\Models\Location;
use App\Modules\Providers\Models\Provider;
use App\Modules\Providers\Models\ProviderAccount;
use App\Modules\Provisioning\Models\CapacityPool;
use App\Modules\Provisioning\Models\PlanProviderMapping;
use App\Modules\Provisioning\Models\PlanResourceRequirement;
use App\Modules\Provisioning\Models\ProvisioningJob;
use App\Modules\Provisioning\Models\Service;
use App\Modules\Security\Models\AbuseReport;
use App\Modules\Security\Models\IpBlock;
use App\Modules\Security\Models\LoginAttempt;
use App\Modules\Security\Models\SecurityEvent;
use App\Modules\Servers\Models\OsTemplate;
use App\Modules\Servers\Models\Server;
use App\Modules\Servers\Models\ServerIpAddress;
use App\Modules\Status\Models\StatusComponent;
use App\Modules\Status\Models\StatusIncident;
use App\Modules\Status\Models\StatusIncidentUpdate;
use App\Modules\Status\Models\StatusSubscriber;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Models\SubscriptionEvent;
use App\Modules\Subscriptions\Models\SubscriptionSchedule;
use App\Modules\Support\Models\CannedResponse;
use App\Modules\Support\Models\ChatConversation;
use App\Modules\Support\Models\ChatMessage;
use App\Modules\Support\Models\ChatTransfer;
use App\Modules\Support\Models\SlaPolicy;
use App\Modules\Support\Models\SpamRule;
use App\Modules\Support\Models\StaffPresence;
use App\Modules\Support\Models\SupportCategory;
use App\Modules\Support\Models\SupportDepartment;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketAttachment;
use App\Modules\Support\Models\TicketEvent;
use App\Modules\Support\Models\TicketMessage;
use App\Modules\Support\Models\TicketSurvey;
use App\Modules\Wallets\Models\Wallet;

// Initially generated by tools/schema/generate.py; maintained by hand since Phase 04. Aliases are stored in polymorphic *_type columns: never rename one.
return [
    'users' => User::class,
    'staff_users' => StaffUser::class,
    'roles' => Role::class,
    'permissions' => Permission::class,
    'mfa_recovery_codes' => MfaRecoveryCode::class,
    'organizations' => Organization::class,
    'organization_members' => OrganizationMember::class,
    'organization_invitations' => OrganizationInvitation::class,
    'customer_profiles' => CustomerProfile::class,
    'addresses' => Address::class,
    'kyc_submissions' => KycSubmission::class,
    'customer_notes' => CustomerNote::class,
    'providers' => Provider::class,
    'provider_accounts' => ProviderAccount::class,
    'locations' => Location::class,
    'product_groups' => ProductGroup::class,
    'products' => Product::class,
    'plans' => Plan::class,
    'configurable_options' => ConfigurableOption::class,
    'configurable_option_values' => ConfigurableOptionValue::class,
    'exchange_rates' => ExchangeRate::class,
    'plan_prices' => PlanPrice::class,
    'option_prices' => OptionPrice::class,
    'tax_rates' => TaxRate::class,
    'coupons' => Coupon::class,
    'plan_provider_mappings' => PlanProviderMapping::class,
    'services' => Service::class,
    'provisioning_jobs' => ProvisioningJob::class,
    'tlds' => Tld::class,
    'tld_prices' => TldPrice::class,
    'domains' => Domain::class,
    'domain_contacts' => DomainContact::class,
    'dns_zones' => DnsZone::class,
    'dns_records' => DnsRecord::class,
    'compute_operations' => ComputeOperation::class,
    'compute_profiles' => ComputeProfile::class,
    'compute_snapshots' => ComputeSnapshot::class,
    'compute_ssh_keys' => ComputeSshKey::class,
    'compute_firewalls' => ComputeFirewall::class,
    'gpu_devices' => GpuDevice::class,
    'hosting_accounts' => HostingAccount::class,
    'hosting_servers' => HostingServer::class,
    'hosting_packages' => HostingPackage::class,
    'hosting_operations' => HostingOperation::class,
    'hosting_webhook_events' => HostingWebhookEvent::class,
    'hosting_migrations' => HostingMigration::class,
    'os_templates' => OsTemplate::class,
    'servers' => Server::class,
    'server_ip_addresses' => ServerIpAddress::class,
    'gpu_models' => GpuModel::class,
    'gpu_allocations' => GpuAllocation::class,
    'mail_domains' => MailDomain::class,
    'mailboxes' => Mailbox::class,
    'mail_aliases' => MailAlias::class,
    'carts' => Cart::class,
    'cart_items' => CartItem::class,
    'orders' => Order::class,
    'order_items' => OrderItem::class,
    'order_status_history' => OrderStatusHistory::class,
    'order_events' => OrderEvent::class,
    'coupon_redemptions' => CouponRedemption::class,
    'wallets' => Wallet::class,
    'subscriptions' => Subscription::class,
    'subscription_events' => SubscriptionEvent::class,
    'billing_entities' => BillingEntity::class,
    'invoice_sequences' => InvoiceSequence::class,
    'invoices' => Invoice::class,
    'invoice_lines' => InvoiceLine::class,
    'credit_notes' => CreditNote::class,
    'billing_runs' => BillingRun::class,
    'invoice_reminders' => InvoiceReminder::class,
    'metered_prices' => MeteredPrice::class,
    'recurring_invoice_templates' => RecurringInvoiceTemplate::class,
    'usage_records' => UsageRecord::class,
    'subscription_schedules' => SubscriptionSchedule::class,
    'ledger_accounts' => LedgerAccount::class,
    'ledger_transactions' => LedgerTransaction::class,
    'ledger_entries' => LedgerEntry::class,
    'payment_gateways' => PaymentGateway::class,
    'sandbox_payment_sessions' => SandboxPaymentSession::class,
    'payments' => Payment::class,
    'payment_allocations' => PaymentAllocation::class,
    'refunds' => Refund::class,
    'gateway_webhook_events' => GatewayWebhookEvent::class,
    'reconciliation_runs' => ReconciliationRun::class,
    'reconciliation_items' => ReconciliationItem::class,
    'support_departments' => SupportDepartment::class,
    'sla_policies' => SlaPolicy::class,
    'tickets' => Ticket::class,
    'ticket_messages' => TicketMessage::class,
    'ticket_attachments' => TicketAttachment::class,
    'canned_responses' => CannedResponse::class,
    'cms_pages' => CmsPage::class,
    'post_categories' => PostCategory::class,
    'posts' => Post::class,
    'kb_categories' => KbCategory::class,
    'kb_articles' => KbArticle::class,
    'faqs' => Faq::class,
    'testimonials' => Testimonial::class,
    'media_assets' => MediaAsset::class,
    'redirects' => Redirect::class,
    'leads' => Lead::class,
    'campaigns' => Campaign::class,
    'attribution_touches' => AttributionTouch::class,
    'newsletter_subscriptions' => NewsletterSubscription::class,
    'affiliates' => Affiliate::class,
    'referral_clicks' => ReferralClick::class,
    'referrals' => Referral::class,
    'affiliate_payouts' => AffiliatePayout::class,
    'commissions' => Commission::class,
    'daily_metrics' => DailyMetric::class,
    'ai_conversations' => AiConversation::class,
    'ai_messages' => AiMessage::class,
    'ai_tool_calls' => AiToolCall::class,
    'ai_feedback' => AiFeedback::class,
    'ai_providers' => AiProvider::class,
    'login_attempts' => LoginAttempt::class,
    'security_events' => SecurityEvent::class,
    'ip_blocks' => IpBlock::class,
    'abuse_reports' => AbuseReport::class,
    'settings' => Setting::class,
    'feature_flags' => FeatureFlag::class,
    'announcements' => Announcement::class,
    'notification_templates' => NotificationTemplate::class,
    'data_export_requests' => DataExportRequest::class,
    'audit_logs' => AuditLog::class,
    'outbox_events' => OutboxEvent::class,
    'user_devices' => UserDevice::class,
    'social_accounts' => SocialAccount::class,
    'organization_domains' => OrganizationDomain::class,
    'organization_sso_connections' => OrganizationSsoConnection::class,
    'catalog_attributes' => CatalogAttribute::class,
    'plan_attribute_values' => PlanAttributeValue::class,
    'addons' => Addon::class,
    'addon_prices' => AddonPrice::class,
    'plan_locations' => PlanLocation::class,
    'quote_requests' => QuoteRequest::class,
    'billing_cycles' => BillingCycle::class,
    'pricing_regions' => PricingRegion::class,
    'organization_price_overrides' => OrganizationPriceOverride::class,
    'capacity_pools' => CapacityPool::class,
    'plan_resource_requirements' => PlanResourceRequirement::class,
    'support_categories' => SupportCategory::class,
    'ticket_events' => TicketEvent::class,
    'ticket_surveys' => TicketSurvey::class,
    'chat_conversations' => ChatConversation::class,
    'chat_messages' => ChatMessage::class,
    'chat_transfers' => ChatTransfer::class,
    'staff_presence' => StaffPresence::class,
    'support_spam_rules' => SpamRule::class,
    'notification_preferences' => NotificationPreference::class,
    'notification_deliveries' => NotificationDelivery::class,
    'push_devices' => PushDevice::class,
    'whatsapp_opt_ins' => WhatsappOptIn::class,
    'status_components' => StatusComponent::class,
    'status_incidents' => StatusIncident::class,
    'status_incident_updates' => StatusIncidentUpdate::class,
    'status_subscribers' => StatusSubscriber::class,
    'approval_policies' => ApprovalPolicy::class,
    'approval_requests' => ApprovalRequest::class,
    'quotations' => Quotation::class,
    'quotation_lines' => QuotationLine::class,
    'enterprise_accounts' => EnterpriseAccount::class,
    'reseller_accounts' => ResellerAccount::class,
    'reseller_customers' => ResellerCustomer::class,
    'report_exports' => ReportExport::class,
    'integration_providers' => IntegrationProvider::class,
    'integration_connections' => IntegrationConnection::class,
    'integration_logs' => IntegrationLog::class,
    'integration_health_checks' => IntegrationHealthCheck::class,
    'integration_alerts' => IntegrationAlert::class,
    'webhook_endpoints' => WebhookEndpoint::class,
    'webhook_deliveries' => WebhookDelivery::class,
    'api_request_logs' => ApiRequestLog::class,
    'oauth_clients' => OauthClient::class,
    'oauth_authorization_codes' => OauthAuthorizationCode::class,
    'oauth_refresh_tokens' => OauthRefreshToken::class,
];
