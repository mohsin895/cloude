<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Catalog;

/**
 * The built-in provider directory. These are definitions of how to reach each provider's public API: where its health check
 * lives, how it authenticates, which versions exist. They are loaded into `integration_providers` by the seeder and can be
 * corrected there without a deployment. A declared capability is a claim by this directory; only a successful probe on a real
 * connection marks it detected.
 *
 * Entries with `linked` are run by a native module that already stores its own encrypted credentials and has real adapters
 * (payment gateways, hosting panels, compute providers, registrars, mailbox server, AI models). The center shows them and links
 * to that module instead of keeping a second copy of the credentials.
 */
final class ProviderCatalog
{
    public const CATEGORIES = [
        'payment' => 'Payment', 'cloud' => 'Cloud providers', 'hosting_panel' => 'Hosting control panels', 'registrar' => 'Domain registrars',
        'dns' => 'DNS providers', 'email' => 'Email providers', 'sms' => 'SMS gateways', 'whatsapp' => 'WhatsApp', 'live_chat' => 'Live chat',
        'cdn' => 'CDN', 'monitoring' => 'Monitoring', 'backup' => 'Backup', 'security' => 'Security', 'ai' => 'AI models',
        'analytics' => 'Analytics', 'advertising' => 'Advertising', 'crm' => 'CRM', 'accounting' => 'Accounting',
    ];

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        $bearer = fn (string $field = 'api_token', string $label = 'API token') => ['style' => 'bearer', 'secret_field' => $field, 'fields' => [['key' => $field, 'label' => $label, 'secret' => true]]];
        $header = fn (string $name, string $field = 'api_key', string $label = 'API key', string $prefix = '') => ['style' => 'header', 'header' => $name, 'prefix' => $prefix, 'secret_field' => $field, 'fields' => [['key' => $field, 'label' => $label, 'secret' => true]]];
        $basic = fn (string $user, string $userLabel, string $pass, string $passLabel) => ['style' => 'basic', 'user_field' => $user, 'pass_field' => $pass, 'fields' => [['key' => $user, 'label' => $userLabel, 'secret' => false], ['key' => $pass, 'label' => $passLabel, 'secret' => true]]];
        $v = fn (string ...$versions) => array_map(fn ($x) => ['version' => $x, 'status' => 'current', 'note' => ''], $versions);
        $native = fn (string $module, string $path, string $note) => ['module' => $module, 'path' => $path, 'note' => $note];

        return [
            // ── 1 Payment
            self::p('stripe', 'Stripe', 'payment', 'Cards and wallets through hosted checkout. Raw card data never touches this platform.', 'https://stripe.com', 'https://docs.stripe.com/api', $bearer('secret_key', 'Secret key'), 'https://api.stripe.com', $v('v1'), ['GET', '/v1/balance'], ['payments' => ['GET', '/v1/balance'], 'customers' => ['GET', '/v1/customers?limit=1']], ['hosted_checkout', 'refunds', 'webhooks'], ['header' => 'Stripe-Signature', 'algorithm' => 'hmac-sha256']),
            self::p('sslcommerz', 'SSLCOMMERZ', 'payment', 'Bangladesh gateway: cards, mobile banking, net banking.', 'https://www.sslcommerz.com', 'https://developer.sslcommerz.com', null, null, [], null, [], ['hosted_checkout', 'refunds', 'ipn'], null, $native('payments', '/admin/settings/payments', 'Gateways, sandbox and live credentials and verification are managed under Payment methods.')),
            self::p('aamarpay', 'aamarPay', 'payment', 'Bangladesh gateway with hosted payment page.', 'https://aamarpay.com', 'https://aamarpay.readme.io', null, null, [], null, [], ['hosted_checkout', 'refunds'], null, $native('payments', '/admin/settings/payments', 'Managed under Payment methods.')),
            self::p('shurjopay', 'shurjoPay', 'payment', 'Bangladesh gateway with hosted payment page.', 'https://shurjopay.com.bd', 'https://shurjopay.com.bd/developers', null, null, [], null, [], ['hosted_checkout', 'refunds'], null, $native('payments', '/admin/settings/payments', 'Managed under Payment methods.')),
            // ── 2 Cloud providers
            self::p('hetzner-cloud', 'Hetzner Cloud', 'cloud', 'Cloud servers, volumes, networks and firewalls.', 'https://www.hetzner.com/cloud', 'https://docs.hetzner.cloud', $bearer(), 'https://api.hetzner.cloud/v1', $v('v1'), ['GET', '/servers?per_page=1'], ['servers' => ['GET', '/servers?per_page=1'], 'ssh_keys' => ['GET', '/ssh_keys?per_page=1'], 'firewalls' => ['GET', '/firewalls?per_page=1']], ['servers', 'ssh_keys', 'firewalls', 'volumes'], null, $native('compute', '/admin/servers', 'Server provisioning through Hetzner uses the compute provider accounts. This entry monitors an account’s API reachability separately.')),
            self::p('digitalocean', 'DigitalOcean', 'cloud', 'Droplets, volumes, load balancers.', 'https://www.digitalocean.com', 'https://docs.digitalocean.com/reference/api', $bearer(), 'https://api.digitalocean.com/v2', $v('v2'), ['GET', '/account'], ['droplets' => ['GET', '/droplets?per_page=1'], 'domains' => ['GET', '/domains?per_page=1']], ['droplets', 'volumes', 'domains']),
            self::p('vultr', 'Vultr', 'cloud', 'Cloud compute and bare metal.', 'https://www.vultr.com', 'https://www.vultr.com/api', $bearer(), 'https://api.vultr.com/v2', $v('v2'), ['GET', '/account'], ['instances' => ['GET', '/instances?per_page=1']], ['instances', 'bare_metal']),
            self::p('linode', 'Akamai Cloud (Linode)', 'cloud', 'Linodes, volumes, NodeBalancers.', 'https://www.linode.com', 'https://www.linode.com/docs/api', $bearer(), 'https://api.linode.com/v4', $v('v4'), ['GET', '/profile'], ['linodes' => ['GET', '/linode/instances?page_size=25']], ['linodes', 'volumes']),
            self::p('proxmox-ve', 'Proxmox VE', 'cloud', 'Self-hosted virtualisation (VPS, VDS).', 'https://www.proxmox.com', 'https://pve.proxmox.com/pve-docs/api-viewer', null, null, [], null, [], ['vm_lifecycle', 'console', 'snapshots'], null, $native('compute', '/admin/servers', 'Hosts, API tokens, TLS and operations are managed under Servers & GPUs.')),
            // ── 3 Hosting control panels
            self::p('cpanel-whm', 'cPanel / WHM', 'hosting_panel', 'Shared and reseller hosting automation.', 'https://cpanel.net', 'https://api.docs.cpanel.net', null, null, [], null, [], ['accounts', 'packages', 'suspend'], null, $native('hosting', '/admin/hosting', 'Panel servers and API tokens are managed under Hosting panels.')),
            self::p('plesk', 'Plesk', 'hosting_panel', 'Hosting automation through the Plesk REST API.', 'https://www.plesk.com', 'https://docs.plesk.com/en-US/obsidian/api-rpc', null, null, [], null, [], ['accounts', 'plans', 'suspend'], null, $native('hosting', '/admin/hosting', 'Managed under Hosting panels.')),
            self::p('directadmin', 'DirectAdmin', 'hosting_panel', 'Hosting automation through DirectAdmin.', 'https://www.directadmin.com', 'https://docs.directadmin.com', null, null, [], null, [], ['accounts', 'packages', 'suspend'], null, $native('hosting', '/admin/hosting', 'Managed under Hosting panels.')),
            // ── 4 Domain registrars
            self::p('dnsimple-registrar', 'DNSimple (registrar)', 'registrar', 'Domain search, registration, renewal and transfer.', 'https://dnsimple.com', 'https://developer.dnsimple.com', null, null, [], null, [], ['search', 'register', 'renew', 'transfer'], null, $native('domains', '/admin/domains', 'Registrar accounts and TLD routing are managed under Domains & DNS.')),
            self::p('gandi', 'Gandi', 'registrar', 'Domain registration and LiveDNS.', 'https://www.gandi.net', 'https://api.gandi.net/docs', $bearer('personal_access_token', 'Personal access token'), 'https://api.gandi.net/v5', $v('v5'), ['GET', '/organization/organizations'], ['domains' => ['GET', '/domain/domains?per_page=1'], 'livedns' => ['GET', '/livedns/domains?per_page=1']], ['search', 'register', 'renew', 'dns']),
            // ── 5 DNS providers
            self::p('cloudflare', 'Cloudflare', 'dns', 'DNS, CDN, WAF and Turnstile through one API.', 'https://www.cloudflare.com', 'https://developers.cloudflare.com/api', $bearer('api_token', 'API token'), 'https://api.cloudflare.com/client/v4', $v('v4'), ['GET', '/user/tokens/verify'], ['zones' => ['GET', '/zones?per_page=1'], 'dns_records' => ['GET', '/zones?per_page=1'], 'accounts' => ['GET', '/accounts?per_page=1']], ['dns', 'cdn', 'waf']),
            self::p('hetzner-dns', 'Hetzner DNS', 'dns', 'Authoritative DNS zones and records.', 'https://www.hetzner.com/dns-console', 'https://dns.hetzner.com/api-docs', $header('Auth-API-Token', 'api_token', 'API token'), 'https://dns.hetzner.com/api/v1', $v('v1'), ['GET', '/zones?per_page=1'], ['zones' => ['GET', '/zones?per_page=1']], ['zones', 'records']),
            self::p('dnsimple-dns', 'DNSimple (DNS)', 'dns', 'Authoritative DNS, DNSSEC.', 'https://dnsimple.com', 'https://developer.dnsimple.com', null, null, [], null, [], ['zones', 'records', 'dnssec'], null, $native('domains', '/admin/domains', 'DNS and registrar accounts are managed under Domains & DNS.')),
            // ── 6 Email providers
            self::p('mailcow', 'Mailcow', 'email', 'Self-hosted mailbox server for business email.', 'https://mailcow.email', 'https://mailcow.docs.apiary.io', null, null, [], null, [], ['domains', 'mailboxes', 'quota'], null, $native('email', '/admin/email', 'Mail servers and operations are managed under Business email.')),
            self::p('postmark', 'Postmark', 'email', 'Transactional email.', 'https://postmarkapp.com', 'https://postmarkapp.com/developer', $header('X-Postmark-Server-Token', 'server_token', 'Server token'), 'https://api.postmarkapp.com', $v('current'), ['GET', '/server'], ['server' => ['GET', '/server'], 'stats' => ['GET', '/stats/outbound']], ['send', 'webhooks', 'stats'], ['header' => 'X-Postmark-Signature', 'algorithm' => 'none']),
            self::p('sendgrid', 'Twilio SendGrid', 'email', 'Transactional and marketing email.', 'https://sendgrid.com', 'https://www.twilio.com/docs/sendgrid/api-reference', $bearer('api_key', 'API key'), 'https://api.sendgrid.com/v3', $v('v3'), ['GET', '/scopes'], ['scopes' => ['GET', '/scopes']], ['send', 'webhooks', 'suppression']),
            self::p('mailgun', 'Mailgun', 'email', 'Transactional email.', 'https://www.mailgun.com', 'https://documentation.mailgun.com', ['style' => 'basic', 'user' => 'api', 'pass_field' => 'api_key', 'fields' => [['key' => 'api_key', 'label' => 'Private API key', 'secret' => true]]], 'https://api.mailgun.net/v3', $v('v3'), ['GET', '/domains?limit=1'], ['domains' => ['GET', '/domains?limit=1']], ['send', 'webhooks', 'suppression'], ['header' => 'X-Mailgun-Signature', 'algorithm' => 'hmac-sha256']),
            // ── 7 SMS gateways
            self::p('twilio-sms', 'Twilio SMS', 'sms', 'Programmable SMS.', 'https://www.twilio.com', 'https://www.twilio.com/docs/sms', $basic('account_sid', 'Account SID', 'auth_token', 'Auth token'), 'https://api.twilio.com/2010-04-01', $v('2010-04-01'), ['GET', '/Accounts/{account_sid}.json'], ['messages' => ['GET', '/Accounts/{account_sid}/Messages.json?PageSize=1']], ['send_sms', 'status_callbacks'], ['header' => 'X-Twilio-Signature', 'algorithm' => 'hmac-sha1']),
            self::p('vonage-sms', 'Vonage SMS', 'sms', 'SMS API.', 'https://www.vonage.com', 'https://developer.vonage.com/en/messaging/sms/overview', ['style' => 'query', 'query' => ['api_key' => 'api_key', 'api_secret' => 'api_secret'], 'secret_field' => 'api_secret', 'fields' => [['key' => 'api_key', 'label' => 'API key', 'secret' => false], ['key' => 'api_secret', 'label' => 'API secret', 'secret' => true]]], 'https://rest.nexmo.com', $v('current'), ['GET', '/account/get-balance'], ['balance' => ['GET', '/account/get-balance']], ['send_sms', 'delivery_receipts']),
            self::p('infobip-sms', 'Infobip', 'sms', 'SMS, WhatsApp and voice. The base URL is specific to your account.', 'https://www.infobip.com', 'https://www.infobip.com/docs/api', $header('Authorization', 'api_key', 'API key', 'App '), null, $v('v2'), ['GET', '/account/1/balance'], ['balance' => ['GET', '/account/1/balance']], ['send_sms', 'delivery_receipts']),
            // ── 8 WhatsApp
            self::p('whatsapp-cloud', 'WhatsApp Business Cloud API', 'whatsapp', 'Template and session messaging through Meta.', 'https://developers.facebook.com/docs/whatsapp', 'https://developers.facebook.com/docs/whatsapp/cloud-api', ['style' => 'bearer', 'secret_field' => 'access_token', 'fields' => [['key' => 'access_token', 'label' => 'Access token', 'secret' => true], ['key' => 'phone_number_id', 'label' => 'Phone number ID', 'secret' => false]]], 'https://graph.facebook.com/{version}', $v('v21.0', 'v20.0'), ['GET', '/{phone_number_id}'], ['phone_number' => ['GET', '/{phone_number_id}']], ['templates', 'session_messages', 'webhooks'], ['header' => 'X-Hub-Signature-256', 'algorithm' => 'hmac-sha256']),
            self::p('twilio-whatsapp', 'Twilio WhatsApp', 'whatsapp', 'WhatsApp through Twilio.', 'https://www.twilio.com/whatsapp', 'https://www.twilio.com/docs/whatsapp', $basic('account_sid', 'Account SID', 'auth_token', 'Auth token'), 'https://api.twilio.com/2010-04-01', $v('2010-04-01'), ['GET', '/Accounts/{account_sid}.json'], [], ['templates', 'session_messages'], ['header' => 'X-Twilio-Signature', 'algorithm' => 'hmac-sha1']),
            // ── 9 Live chat
            self::p('builtin-chat', 'Built-in live chat', 'live_chat', 'The platform’s own chat widget, queues and agents.', null, null, null, null, [], null, [], ['chat', 'transfer', 'offline_form'], null, $native('support', '/admin/chat', 'Departments, agents and chat settings are managed under Live chat.')),
            self::p('intercom', 'Intercom', 'live_chat', 'Messenger, inbox and contacts.', 'https://www.intercom.com', 'https://developers.intercom.com', $bearer('access_token', 'Access token'), 'https://api.intercom.io', $v('2.11', '2.10'), ['GET', '/me'], ['contacts' => ['GET', '/contacts?per_page=1']], ['contacts', 'conversations', 'webhooks'], ['header' => 'X-Hub-Signature', 'algorithm' => 'hmac-sha1']),
            // ── 10 CDN
            self::p('bunny', 'Bunny CDN', 'cdn', 'Pull zones, storage and purge.', 'https://bunny.net', 'https://docs.bunny.net/reference', $header('AccessKey', 'api_key', 'Account API key'), 'https://api.bunny.net', $v('current'), ['GET', '/pullzone?perPage=5&page=1'], ['pull_zones' => ['GET', '/pullzone?perPage=5&page=1']], ['pull_zones', 'purge']),
            self::p('fastly', 'Fastly', 'cdn', 'Edge cloud and instant purge.', 'https://www.fastly.com', 'https://www.fastly.com/documentation/reference/api', $header('Fastly-Key', 'api_token', 'API token'), 'https://api.fastly.com', $v('current'), ['GET', '/tokens/self'], ['services' => ['GET', '/service']], ['services', 'purge']),
            // ── 11 Monitoring
            self::p('betterstack', 'Better Stack Uptime', 'monitoring', 'Uptime monitors, incidents and status pages.', 'https://betterstack.com', 'https://betterstack.com/docs/uptime/api', $bearer(), 'https://uptime.betterstack.com/api/v2', $v('v2'), ['GET', '/monitors?per_page=1'], ['monitors' => ['GET', '/monitors?per_page=1']], ['monitors', 'incidents']),
            self::p('datadog', 'Datadog', 'monitoring', 'Metrics, logs and monitors. The base URL depends on your Datadog site.', 'https://www.datadoghq.com', 'https://docs.datadoghq.com/api', $header('DD-API-KEY', 'api_key', 'API key'), 'https://api.datadoghq.com', $v('v1', 'v2'), ['GET', '/api/v1/validate'], ['validate' => ['GET', '/api/v1/validate']], ['metrics', 'monitors', 'logs']),
            self::p('sentry', 'Sentry', 'monitoring', 'Error and performance monitoring.', 'https://sentry.io', 'https://docs.sentry.io/api', $bearer('auth_token', 'Auth token'), 'https://sentry.io/api/0', $v('0'), ['GET', '/organizations/'], ['organizations' => ['GET', '/organizations/']], ['issues', 'releases', 'webhooks'], ['header' => 'Sentry-Hook-Signature', 'algorithm' => 'hmac-sha256']),
            // ── 12 Backup
            self::p('backblaze-b2', 'Backblaze B2', 'backup', 'Object storage for backups.', 'https://www.backblaze.com/cloud-storage', 'https://www.backblaze.com/apidocs', $basic('key_id', 'Application key ID', 'application_key', 'Application key'), 'https://api.backblazeb2.com/b2api/v3', $v('v3'), ['GET', '/b2_authorize_account'], ['authorize' => ['GET', '/b2_authorize_account']], ['buckets', 'lifecycle']),
            self::p('hetzner-storage', 'Hetzner Storage Box', 'backup', 'Backup storage over SFTP/BorgBackup. No HTTP API probe is available here.', 'https://www.hetzner.com/storage/storage-box', 'https://docs.hetzner.com/storage/storage-box', ['style' => 'none', 'fields' => [['key' => 'host', 'label' => 'Host', 'secret' => false], ['key' => 'username', 'label' => 'Username', 'secret' => false], ['key' => 'password', 'label' => 'Password', 'secret' => true]]], null, [], null, [], ['sftp', 'borg']),
            // ── 13 Security
            self::p('turnstile', 'Cloudflare Turnstile', 'security', 'Bot challenge for forms.', 'https://www.cloudflare.com/products/turnstile', 'https://developers.cloudflare.com/turnstile', ['style' => 'none', 'fields' => [['key' => 'site_key', 'label' => 'Site key', 'secret' => false], ['key' => 'secret_key', 'label' => 'Secret key', 'secret' => true]]], 'https://challenges.cloudflare.com', [], null, [], ['captcha']),
            self::p('abuseipdb', 'AbuseIPDB', 'security', 'IP reputation lookups.', 'https://www.abuseipdb.com', 'https://docs.abuseipdb.com', $header('Key', 'api_key', 'API key'), 'https://api.abuseipdb.com/api/v2', $v('v2'), ['GET', '/check?ipAddress=1.1.1.1&maxAgeInDays=1'], ['check' => ['GET', '/check?ipAddress=1.1.1.1&maxAgeInDays=1']], ['ip_reputation']),
            // ── 14 AI models
            self::p('openai', 'OpenAI', 'ai', 'Language models.', 'https://openai.com', 'https://platform.openai.com/docs/api-reference', null, null, [], null, [], ['chat', 'embeddings'], null, $native('ai', '/admin/ai', 'Models, keys, limits and tool access are managed under AI copilot.')),
            self::p('anthropic', 'Anthropic', 'ai', 'Claude models.', 'https://www.anthropic.com', 'https://docs.anthropic.com/en/api', null, null, [], null, [], ['chat'], null, $native('ai', '/admin/ai', 'Managed under AI copilot.')),
            self::p('gemini', 'Google Gemini', 'ai', 'Gemini models.', 'https://ai.google.dev', 'https://ai.google.dev/api', null, null, [], null, [], ['chat', 'embeddings'], null, $native('ai', '/admin/ai', 'Managed under AI copilot.')),
            self::p('mistral', 'Mistral AI', 'ai', 'Mistral models.', 'https://mistral.ai', 'https://docs.mistral.ai/api', null, null, [], null, [], ['chat', 'embeddings'], null, $native('ai', '/admin/ai', 'Managed under AI copilot.')),
            // ── 15 Analytics
            self::p('posthog', 'PostHog', 'analytics', 'Product analytics. The base URL depends on your region or self-hosting.', 'https://posthog.com', 'https://posthog.com/docs/api', $bearer('personal_api_key', 'Personal API key'), 'https://us.posthog.com/api', $v('current'), ['GET', '/users/@me/'], ['user' => ['GET', '/users/@me/']], ['events', 'insights']),
            self::p('ga4', 'Google Analytics 4 (Measurement Protocol)', 'analytics', 'Server-side conversion events sent after a payment is verified. Write-only: Google offers no read endpoint, so it is validated through the Measurement Protocol debug endpoint instead of a health check.', 'https://analytics.google.com', 'https://developers.google.com/analytics/devguides/collection/protocol/ga4', ['style' => 'query', 'query' => ['api_secret' => 'api_secret'], 'secret_field' => 'api_secret', 'fields' => [['key' => 'api_secret', 'label' => 'Measurement Protocol API secret', 'secret' => true]]], 'https://www.google-analytics.com', $v('mp'), null, [], ['measurement_protocol', 'conversions']),
            self::p('plausible', 'Plausible', 'analytics', 'Privacy-friendly web analytics.', 'https://plausible.io', 'https://plausible.io/docs/stats-api', ['style' => 'bearer', 'secret_field' => 'api_key', 'fields' => [['key' => 'api_key', 'label' => 'Stats API key', 'secret' => true], ['key' => 'site_id', 'label' => 'Site domain', 'secret' => false]]], 'https://plausible.io/api/v1', $v('v1'), ['GET', '/stats/realtime/visitors?site_id={site_id}'], ['visitors' => ['GET', '/stats/realtime/visitors?site_id={site_id}']], ['stats']),
            // ── 16 Advertising
            self::p('meta-ads', 'Meta Marketing API', 'advertising', 'Facebook and Instagram ads reporting.', 'https://developers.facebook.com/docs/marketing-apis', 'https://developers.facebook.com/docs/marketing-api', $bearer('access_token', 'Access token'), 'https://graph.facebook.com/{version}', $v('v21.0', 'v20.0'), ['GET', '/me?fields=id'], ['ad_accounts' => ['GET', '/me/adaccounts?limit=1']], ['ad_accounts', 'insights']),
            self::p('tiktok-ads', 'TikTok Marketing API', 'advertising', 'TikTok ads reporting.', 'https://business-api.tiktok.com', 'https://business-api.tiktok.com/portal/docs', $header('Access-Token', 'access_token', 'Access token'), 'https://business-api.tiktok.com/open_api/{version}', $v('v1.3'), ['GET', '/user/info/'], ['user' => ['GET', '/user/info/']], ['advertisers', 'reports']),
            // ── 17 CRM
            self::p('hubspot', 'HubSpot', 'crm', 'Contacts, companies, deals.', 'https://www.hubspot.com', 'https://developers.hubspot.com/docs/api/overview', $bearer('access_token', 'Private app token'), 'https://api.hubapi.com', $v('v3'), ['GET', '/account-info/v3/details'], ['contacts' => ['GET', '/crm/v3/objects/contacts?limit=1'], 'companies' => ['GET', '/crm/v3/objects/companies?limit=1'], 'deals' => ['GET', '/crm/v3/objects/deals?limit=1']], ['contacts', 'companies', 'deals', 'webhooks'], ['header' => 'X-HubSpot-Signature-v3', 'algorithm' => 'hmac-sha256']),
            self::p('pipedrive', 'Pipedrive', 'crm', 'Sales pipeline CRM.', 'https://www.pipedrive.com', 'https://developers.pipedrive.com/docs/api/v1', ['style' => 'query', 'query' => ['api_token' => 'api_token'], 'secret_field' => 'api_token', 'fields' => [['key' => 'api_token', 'label' => 'API token', 'secret' => true]]], 'https://api.pipedrive.com/v1', $v('v1'), ['GET', '/users/me'], ['persons' => ['GET', '/persons?limit=1'], 'deals' => ['GET', '/deals?limit=1']], ['persons', 'deals', 'webhooks']),
            // ── 18 Accounting
            self::p('moneybird', 'Moneybird', 'accounting', 'Invoices and bookkeeping.', 'https://www.moneybird.com', 'https://developer.moneybird.com', $bearer('api_token', 'API token'), 'https://moneybird.com/api/v2', $v('v2'), ['GET', '/administrations.json'], ['administrations' => ['GET', '/administrations.json']], ['invoices', 'contacts']),
            self::p('invoiceninja', 'Invoice Ninja', 'accounting', 'Invoicing. Cloud or self-hosted; set the base URL of your installation.', 'https://invoiceninja.com', 'https://api-docs.invoicing.co', $header('X-API-TOKEN', 'api_token', 'API token'), 'https://invoicing.co/api/v1', $v('v1'), ['GET', '/ping'], ['ping' => ['GET', '/ping']], ['invoices', 'clients']),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $auth
     * @param  list<array<string, string>>  $versions
     * @param  array{0:string,1:string}|null  $health
     * @param  array<string, array{0:string,1:string}>  $probes
     * @param  list<string>  $capabilities
     * @param  array<string, string>|null  $webhook
     * @param  array<string, string>|null  $linked
     * @return array<string, mixed>
     */
    private static function p(string $slug, string $name, string $category, string $description, ?string $website, ?string $docs, ?array $auth, ?string $baseUrl, array $versions, ?array $health, array $probes, array $capabilities, ?array $webhook = null, ?array $linked = null): array
    {
        return [
            'slug' => $slug, 'name' => $name, 'category' => $category, 'description' => $description, 'website' => $website, 'docs_url' => $docs,
            'auth' => $auth ?? ['style' => 'none', 'fields' => []], 'base_url' => $baseUrl, 'versions' => $versions, 'default_version' => $versions[0]['version'] ?? null,
            'health' => $health === null ? null : ['method' => $health[0], 'path' => $health[1], 'expect' => '2xx'],
            'probes' => array_map(fn ($p) => ['method' => $p[0], 'path' => $p[1]], $probes), 'capabilities' => $capabilities, 'webhook' => $webhook, 'linked' => $linked,
        ];
    }
}
