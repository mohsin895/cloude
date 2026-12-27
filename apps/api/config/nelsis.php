<?php

return [

    /*
    | Presentation timezone. Storage is always UTC (app.timezone and the PostgreSQL session are UTC).
    | Timestamps in responses are ISO 8601 with offset in this timezone, unless the request sends a valid
    | X-Timezone header or the authenticated user has a timezone set. meta.generated_at is always UTC (Z).
    */
    'display_timezone' => env('APP_DISPLAY_TIMEZONE', 'Asia/Dhaka'),

    'money' => [
        // Storage precision for DECIMAL(19,4) money columns (sub-unit precision for FX and tax maths).
        'storage_scale' => 4,
        'default_currency' => env('DEFAULT_CURRENCY', 'BDT'),
        'enabled_currencies' => array_values(array_filter(explode(',', (string) env('ENABLED_CURRENCIES', 'BDT,USD')))),
    ],

    'api' => [
        'version' => 'v1',
        'page_size' => 25,
        'max_page_size' => 100,
        'site_key' => env('NELSIS_SITE_KEY'),
        'error_docs_url' => env('API_ERROR_DOCS_URL', 'https://docs.nelsis.cloud/errors'),
    ],

    // Front-end origins used in links sent by email (the API itself serves no pages).
    'website' => [
        'url' => env('WEBSITE_URL'),
        'revalidate_secret' => env('WEBSITE_REVALIDATE_SECRET'),
    ],
    'portal_url' => env('PORTAL_URL') ?: env('WEBSITE_URL', 'http://localhost:3000'),
    'admin_url' => env('ADMIN_URL') ?: env('WEBSITE_URL', 'http://localhost:3000'),

    'registrar' => [
        // "null" answers every availability question with "unknown" until a registrar contract and API
        // credentials exist. No domain is ever reported available or registered without a real registrar.
        // "accounts" routes each TLD to the registrar account assigned to it; "null" is a kill switch.
        'driver' => env('REGISTRAR_DRIVER') ?: 'accounts',
    ],

    'domains' => [
        'timeout' => (int) env('DOMAINS_TIMEOUT', 45),
        'max_attempts' => 5,
        'retry_delays' => [30, 120, 600, 1800, 7200],
        'poll_seconds' => [5, 15, 60, 300, 900, 3600],   // wait between reads of a pending registration, renewal or transfer
        'confirm_deadline' => ['register' => 3 * 3600, 'renew' => 3 * 3600, 'transfer_in' => 9 * 86400, 'default' => 3600], // seconds before staff are asked to look
        'reminder_days' => [60, 30, 14, 7, 1],
        'sync_stale_hours' => 24,
        'webhook_secret_bytes' => 32,
        'bulk_max' => 100,
    ],

    'email' => [
        'timeout' => (int) env('EMAIL_PROVIDER_TIMEOUT', 45),
        'max_attempts' => 5,
        'retry_delays' => [30, 120, 600, 1800, 7200],
        'poll_seconds' => [5, 15, 60, 300, 900],
        'confirm_deadline' => ['default' => 1800],     // seconds before staff are asked to look at an unconfirmed change
        'webhook_secret_bytes' => 32,
        'quota_alert_thresholds' => [80, 90, 100],
        'dns_recheck_minutes' => 30,                   // unverified domains are re-checked this often (up to 3 days)
        'sync_stale_minutes' => 60,
        'password_min_length' => 12,
        'migration_ports' => [143, 993],
        'dns_fixture' => env('EMAIL_DNS_FIXTURE'),     // end-to-end suite only; ignored in production
    ],

    /*
    | Anonymous public GET endpoints that may be cached by browsers, the CDN and the website. Regex (no delimiters) => s-maxage seconds.
    | Anything not listed keeps the default no-store. Never list a path whose answer depends on who is asking.
    */
    'cache' => [
        'public' => [
            'site' => 300, 'categories' => 300, 'categories/[a-z0-9-]+/plans' => 300, 'tlds' => 300, 'locations' => 600, 'redirects' => 120, 'tracking' => 120,
            'faqs' => 600,
            'testimonials' => 600, 'posts' => 120, 'posts/[a-z0-9-]+' => 300, 'pages/[a-z0-9-]+' => 300, 'products/[a-z0-9-]+' => 300,
            'kb/categories' => 300, 'kb/articles/[a-z0-9-]+' => 300, 'status' => 15,
        ],
    ],

    'security' => [
        // Build steps (image build, `artisan package:discover`) boot the app without a full environment. Never set at run time.
        'skip_production_guard' => (bool) env('NELSIS_SKIP_PRODUCTION_GUARD', false),
        // Always enforced in production, whatever this says (see EnsureStaffMfa).
        'staff_mfa_required' => (bool) env('STAFF_MFA_REQUIRED', true),

        // Origin lock for a WAF / DDoS edge (Cloudflare, Fastly, an nginx front). When set, every request except the
        // health probes must carry the same value in X-Origin-Auth, which the edge adds. Direct hits on the origin get 403.
        'origin_secret' => env('ORIGIN_AUTH_SECRET'),
        // Header in which the edge passes the real client address (Cloudflare: CF-Connecting-IP). Trusted only after the origin secret matched.
        'client_ip_header' => env('EDGE_CLIENT_IP_HEADER'),
        // Scales the generic per-minute limiters (api, pricing, catalog, cart, domain-check). Never the sign-in, payment or webhook limiters.
        'rate_limit_multiplier' => (float) env('RATE_LIMIT_MULTIPLIER', 1.0),

        // Account lockout: after `threshold` failed sign-ins within `window_seconds` the account is locked
        // for base_minutes, doubling with each further lockout in 24 hours, capped at max_minutes.
        'lockout' => [
            'threshold' => (int) env('LOGIN_MAX_ATTEMPTS', 5),
            'window_seconds' => (int) env('LOGIN_WINDOW_SECONDS', 900),
            'base_minutes' => (int) env('LOCKOUT_BASE_MINUTES', 15),
            'max_minutes' => (int) env('LOCKOUT_MAX_MINUTES', 360),
        ],

        // Brute-force / credential-stuffing detection per source IP. Crossing either limit blocks the IP.
        'brute_force' => [
            'window_seconds' => 600,
            'max_failures' => (int) env('BRUTE_FORCE_MAX_FAILURES', 30),
            'max_accounts' => (int) env('BRUTE_FORCE_MAX_ACCOUNTS', 10),
            'block_minutes' => (int) env('BRUTE_FORCE_BLOCK_MINUTES', 60),
        ],

        'mfa' => [
            'challenge_ttl_seconds' => 300,
            'challenge_max_attempts' => 5,
            'recovery_attempts_per_hour' => 5,
            'device_trust_days' => (int) env('MFA_DEVICE_TRUST_DAYS', 30), // customers only; staff always enter a code
        ],

        // Session lifetimes (minutes). Idle sessions expire even before their absolute lifetime.
        'sessions' => [
            'customer_minutes' => 1440,
            'customer_remember_minutes' => 43200,
            'customer_idle_minutes' => (int) env('CUSTOMER_IDLE_MINUTES', 20160),
            'staff_minutes' => 720,
            'staff_idle_minutes' => (int) env('STAFF_IDLE_MINUTES', 60),
            'api_token_max_days' => 365,
        ],

        // Comma-separated CIDRs allowed to reach any staff endpoint (empty = no global restriction).
        'staff_allowed_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('STAFF_ALLOWED_IPS', ''))))),

        'invitations' => [
            'ttl_days' => 7,
            'max_sends' => 5,
        ],
    ],

    'idempotency' => [
        'ttl_hours' => 24,
    ],

    // Adds meta.demo=true to responses. Only honoured in local/testing (never in production).
    'demo_data' => (bool) env('NELSIS_DEMO_DATA', false),

    'slow_query_ms' => (int) env('SLOW_QUERY_MS', 500),

    'orders' => [
        // Unpaid orders are cancelled (invoice voided, capacity and coupon released) after this window,
        // unless a bank transfer has been reported and is waiting for staff verification.
        'payment_window_hours' => (int) env('ORDER_PAYMENT_WINDOW_HOURS', 72),
        'cart_ttl_days' => (int) env('CART_TTL_DAYS', 30),
        // Reminder emails for carts left idle, only to signed-in customers who opted in to marketing email.
        'cart_reminders' => (bool) env('CART_REMINDERS', true),
        'cart_reminder_after_hours' => (int) env('CART_REMINDER_AFTER_HOURS', 24),
        'max_cart_items' => 25,
        // Prefix of the billing entity that issues order invoices. Empty: the only active entity.
        'billing_entity' => env('ORDER_BILLING_ENTITY', ''),
    ],

    // Control panel automation (Phase 09).
    'hosting' => [
        'timeout' => (int) env('HOSTING_PANEL_TIMEOUT', 60),
        // Panels on private/loopback addresses are refused unless this is on (development and tests only).
        'allow_private_hosts' => (bool) env('HOSTING_ALLOW_PRIVATE_HOSTS', in_array(env('APP_ENV'), ['local', 'testing'], true)),
        // Turning TLS verification off for a server only takes effect where this is allowed.
        'allow_insecure_tls' => (bool) env('HOSTING_ALLOW_INSECURE_TLS', false),
        // Plain HTTP to panels exists only for the end-to-end suite's local fake WHM; production always uses HTTPS.
        'scheme' => env('APP_ENV') === 'production' ? 'https' : (env('HOSTING_PANEL_SCHEME', 'https') === 'http' ? 'http' : 'https'),
        'max_attempts' => 5,
        'retry_delays' => [30, 120, 600, 1800, 7200], // seconds before attempt 2, 3, 4, 5, ...
        'webhook_tolerance' => 300,
        'contact_email_fallback' => env('HOSTING_CONTACT_FALLBACK', 'hosting@nelsis.example'),
    ],

    // Infrastructure control plane (Phase 10).
    'compute' => [
        'timeout' => (int) env('COMPUTE_TIMEOUT', 60),
        'allow_private_hosts' => (bool) env('COMPUTE_ALLOW_PRIVATE_HOSTS', in_array(env('APP_ENV'), ['local', 'testing'], true)),
        'allow_insecure_tls' => (bool) env('COMPUTE_ALLOW_INSECURE_TLS', false),
        // Plain HTTP exists only for the end-to-end suite's local fake Proxmox; production always uses HTTPS.
        'scheme' => env('APP_ENV') === 'production' ? 'https' : (env('COMPUTE_SCHEME', 'https') === 'http' ? 'http' : 'https'),
        'max_attempts' => 5,
        'retry_delays' => [30, 120, 600, 1800, 7200],
        'poll_seconds' => [3, 5, 10, 20, 30, 60],   // wait between polls of a provider task, then the last value
        'deadlines' => ['create' => 3600, 'reinstall' => 3600, 'resize' => 3600, 'backup_create' => 7200, 'default' => 900], // seconds a task may take
        'secret_ttl_hours' => 168,
        'sample_retention_days' => 35,
        'agent_tolerance' => 300,
    ],

    'billing' => [
        // Calendar boundaries (invoice years, usage months, recurring anchors) are taken in this zone.
        // Stored timestamps and subscription periods are UTC.
        'timezone' => env('BILLING_TIMEZONE', env('APP_DISPLAY_TIMEZONE', 'Asia/Dhaka')),
        'reporting_currency' => env('REPORTING_CURRENCY', env('DEFAULT_CURRENCY', 'BDT')),
        // Defaults for late-payment handling; staff can change them in the admin console (settings group "billing").
        'renewal_lead_days' => 7,
        'due_days' => 7,
        'grace_days' => 7,
        'terminate_after_days' => 30,
        'reminder_days_before' => [7, 3, 1],
        'reminder_days_after' => [1, 3, 7],
    ],

    'legal' => [
        // Bump when the Terms of Service change; every order records the version the customer accepted.
        'terms_version' => env('TERMS_VERSION', '1'),
        'terms_url' => env('TERMS_URL', '/legal/terms-of-service'),
        'refund_policy_url' => env('REFUND_POLICY_URL', '/legal/refund-policy'),
    ],

    'payments' => [
        // Development-only gateway that stands in for a payment provider. Refused in production.
        'sandbox' => (bool) env('PAYMENTS_SANDBOX', false),
        'webhook_tolerance_seconds' => 300,
        // Extra gateway drivers: ['driver_key' => FullyQualifiedClass::class]. A class implementing ProviderGateway is all a
        // new provider needs; billing and checkout only ever see the GatewayDriver contract.
        'drivers' => [],
        // Environments in which a gateway may be switched to live mode. Everywhere else live mode is refused, so a
        // development or staging copy can never charge real cards by accident.
        'live_environments' => array_values(array_filter(explode(',', (string) env('PAYMENTS_LIVE_ENVIRONMENTS', 'production')))),
        // Pending payments older than this many minutes are asked about by nelsis:payments:reconcile; older than the
        // give-up window (days) they are closed as abandoned (a late confirmation from the provider is still honoured).
        'reconcile_after_minutes' => 20,
        'abandon_after_hours' => 36,
        'health_failures_before_down' => 3,
        // shurjoPay does not state its base URLs on its public page; these are the ones its SDKs use. Confirm them with
        // your shurjoPay account manager before use.
        'shurjopay' => [
            'sandbox_url' => env('SHURJOPAY_SANDBOX_URL', 'https://sandbox.shurjopayment.com'),
            'live_url' => env('SHURJOPAY_LIVE_URL', 'https://engine.shurjopayment.com'),
        ],
    ],

    // Phase 14 ----------------------------------------------------------------------------------------
    'notifications' => [
        // Inbound contact-form notifications (Marketing module).
        'sales_email' => env('SALES_NOTIFY_EMAIL'),
        'support_email' => env('SUPPORT_NOTIFY_EMAIL'),

        // Channels without credentials report themselves unavailable and every message is recorded as skipped.
        // "log" drivers exist for local development and tests only and are refused elsewhere.
        'sms' => [
            'driver' => env('SMS_DRIVER', 'none'), // none | twilio | log
            'twilio' => ['sid' => env('TWILIO_SID'), 'token' => env('TWILIO_AUTH_TOKEN'), 'from' => env('TWILIO_FROM'), 'messaging_service_sid' => env('TWILIO_MESSAGING_SERVICE_SID')],
        ],
        'push' => [
            'driver' => env('PUSH_DRIVER', 'none'), // none | fcm | log
            'fcm' => ['project_id' => env('FCM_PROJECT_ID'), 'client_email' => env('FCM_CLIENT_EMAIL'), 'private_key' => env('FCM_PRIVATE_KEY')],
        ],
        'whatsapp' => [
            'driver' => env('WHATSAPP_DRIVER', 'none'), // none | cloud | log
            'api_version' => env('WHATSAPP_API_VERSION', 'v21.0'),
            'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
            'access_token' => env('WHATSAPP_ACCESS_TOKEN'),
            'app_secret' => env('WHATSAPP_APP_SECRET'),         // verifies X-Hub-Signature-256 on webhooks
            'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),     // answers the webhook subscription handshake
        ],
        'extra_channels' => [],
    ],

    'support' => [
        'attachments' => [
            'disk' => env('SUPPORT_ATTACHMENT_DISK', 'private'),
            'max_bytes' => 10 * 1024 * 1024,
            'max_files_per_message' => 5,
            'daily_bytes_per_sender' => 50 * 1024 * 1024,
            'allowed' => ['png', 'jpg', 'jpeg', 'webp', 'pdf', 'txt', 'log', 'csv', 'json', 'zip'],
            // ClamAV daemon (clamd). When set, every file is scanned; an unreachable daemon leaves files
            // "pending" and undownloadable. In production with require_scan=true, no daemon means no downloads.
            'clamd' => ['host' => env('CLAMD_HOST'), 'port' => (int) env('CLAMD_PORT', 3310)],
            'require_scan' => (bool) env('SUPPORT_REQUIRE_SCAN', false),
        ],
        'sla' => ['resolved_auto_close_days' => 5, 'survey_days' => 14],
        'chat' => [
            'enabled' => (bool) env('SUPPORT_CHAT_ENABLED', true),
            'presence_ttl_seconds' => 90,
            'idle_end_minutes' => 30,
            'missed_after_minutes' => 10,
            'max_message_chars' => 4000,
        ],
        'spam' => ['reject_score' => 8, 'flag_score' => 4, 'min_form_seconds' => 3, 'disposable_domains' => ['mailinator.com', 'guerrillamail.com', '10minutemail.com', 'tempmail.com', 'yopmail.com']],
    ],

    'status' => ['subscriber_batch' => 200],

    'integrations' => [
        // Only local development and tests may call http:// or private addresses (webhook targets, provider hosts).
        'allow_insecure_targets' => (bool) env('NELSIS_ALLOW_INSECURE_TARGETS', false),
        'webhook_user_agent' => 'Nelsis-Webhooks/1.0',
        'event_api_version' => '2027-01',
        'oauth' => ['code_ttl_seconds' => 600, 'access_ttl_seconds' => 3600, 'refresh_ttl_days' => 30],
        'sandbox_prefix' => 'ncl_sbx_',
    ],
];
