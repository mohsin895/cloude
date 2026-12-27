"""
NELSIS CLOUD database schema definition (scaffolding source).

Used once to generate the initial migrations and models in app/Modules/*/. After generation, the
migration files are the source of truth: schema changes are made with NEW migrations (see
docs/database/migrations.md), never by editing this file and regenerating over released migrations.

Column DSL: "name:type[:arg][:mod...]"
  types   ulid | str[:len] | text | int | bigint | smallint | bool | json | date | ts | ip | cidr
          | dec:p,s | money | currency | country | citext | enum:a,b,c | fk:table | morph | password | secret | secretjson
  mods    null | unique | index | default=x | restrict | cascade | setnull | cur=col (money currency column)
          | signed (money may be negative) | inverse=name (hasMany name on parent)
Money columns are DECIMAL(19,4) and must be paired with a currency column (default "currency").
"""

M = {}  # module -> {"order": int, "tables": [...]}


def T(module, order, table, model, cols, *, uniques=(), indexes=(), checks=(), append_only=False,
      audit=False, timestamps=True, pk="ulid", raw=(), hidden=()):
    M.setdefault(module, {"tables": []})
    M[module]["tables"].append(dict(order=order, table=table, model=model, cols=cols, uniques=uniques,
                                    indexes=indexes, checks=checks, append_only=append_only, audit=audit,
                                    timestamps=timestamps, pk=pk, raw=raw, hidden=hidden))


CYCLES = "hourly,monthly,quarterly,semiannual,annual,biennial,triennial"

# ───────────────────────── Identity (001000) ─────────────────────────
T("Identity", 1000, "users", "User", [
    "name:str:120", "email:citext:unique", "email_verified_at:ts:null", "password:password",
    "phone:str:32:null", "country_code:country:null", "locale:str:10:default=en", "timezone:str:64:null",
    "status:enum:active,suspended,closed:default=active",
    "mfa_secret:secret:null", "mfa_enabled_at:ts:null", "last_login_at:ts:null", "last_login_ip:ip:null",
    "remember_token:str:100:null",
], hidden=("password", "remember_token", "mfa_secret"), audit=True)
T("Identity", 1001, "staff_users", "StaffUser", [
    "name:str:120", "email:citext:unique", "password:password", "status:enum:active,suspended:default=active",
    "mfa_secret:secret:null", "mfa_enabled_at:ts:null", "timezone:str:64:null",
    "last_login_at:ts:null", "last_login_ip:ip:null", "remember_token:str:100:null",
], hidden=("password", "remember_token", "mfa_secret"), audit=True)
T("Identity", 1002, "roles", "Role", [
    "guard:enum:customer,staff", "slug:str:64", "name:str:120", "description:text:null", "is_system:bool:default=false",
], uniques=(("guard", "slug"),), audit=True)
T("Identity", 1003, "permissions", "Permission", [
    "name:str:120:unique", "module:str:40", "description:text:null",
])
T("Identity", 1004, "permission_role", "PermissionRole", [
    "role_id:fk:roles:cascade", "permission_id:fk:permissions:cascade",
], uniques=(("role_id", "permission_id"),), timestamps=False, pk="none")
T("Identity", 1005, "staff_role", "StaffRole", [
    "staff_user_id:fk:staff_users:cascade", "role_id:fk:roles:restrict",
], uniques=(("staff_user_id", "role_id"),), pk="none")
T("Identity", 1006, "mfa_recovery_codes", "MfaRecoveryCode", [
    "owner:morph", "code_hash:str:255", "used_at:ts:null",
], hidden=("code_hash",))

# ───────────────────────── Companies (002000) ─────────────────────────
T("Companies", 2000, "organizations", "Organization", [
    "name:str:160", "legal_name:str:200:null", "slug:str:80:unique", "tax_id:str:64:null",
    "country_code:country:null", "default_currency:currency", "timezone:str:64:null",
    "status:enum:active,suspended,closed:default=active",
    "kyc_status:enum:not_required,pending,verified,rejected:default=not_required",
    "credit_limit:money:cur=default_currency:default=0", "owner_id:fk:users:restrict",
], audit=True)
T("Companies", 2001, "organization_members", "OrganizationMember", [
    "organization_id:fk:organizations:cascade:inverse=members", "user_id:fk:users:cascade:inverse=memberships",
    "role_id:fk:roles:restrict", "invited_by:fk:users:setnull:null",
], uniques=(("organization_id", "user_id"),), audit=True)
T("Companies", 2002, "organization_invitations", "OrganizationInvitation", [
    "organization_id:fk:organizations:cascade:inverse=invitations", "email:citext", "role_id:fk:roles:restrict",
    "token_hash:str:64:unique", "expires_at:ts", "accepted_at:ts:null", "invited_by:fk:users:setnull:null",
], hidden=("token_hash",))

# ───────────────────────── Customers (003000) ─────────────────────────
T("Customers", 3000, "customer_profiles", "CustomerProfile", [
    "user_id:fk:users:cascade:unique", "phone_verified_at:ts:null", "marketing_consent:bool:default=false",
    "marketing_consent_at:ts:null", "signup_source:str:64:null", "signup_utm:json:null",
])
T("Customers", 3001, "addresses", "Address", [
    "organization_id:fk:organizations:cascade:inverse=addresses", "type:enum:billing,registrant,technical:default=billing",
    "line1:str:200", "line2:str:200:null", "city:str:120", "region:str:120:null", "postal_code:str:20:null",
    "country_code:country", "is_default:bool:default=false",
])
T("Customers", 3002, "kyc_submissions", "KycSubmission", [
    "organization_id:fk:organizations:restrict:inverse=kycSubmissions", "submitted_by:fk:users:restrict",
    "document_type:enum:national_id,passport,trade_license,incorporation,other", "document_path:str:500",
    "status:enum:pending,approved,rejected:default=pending", "reviewed_by:fk:staff_users:setnull:null",
    "reviewed_at:ts:null", "rejection_reason:text:null",
], audit=True)
T("Customers", 3003, "customer_notes", "CustomerNote", [
    "organization_id:fk:organizations:cascade:inverse=notes", "author_id:fk:staff_users:restrict",
    "body:text", "pinned:bool:default=false",
])

# ───────────────────────── Providers (004000) ─────────────────────────
T("Providers", 4000, "providers", "Provider", [
    "adapter:str:64:unique", "name:str:120",
    "type:enum:manual,hosting_panel,virtualization,cloud,dedicated,registrar,email,ssl,cdn,backup",
    "status:enum:active,disabled:default=active",
], audit=True)
T("Providers", 4001, "provider_accounts", "ProviderAccount", [
    "provider_id:fk:providers:restrict:inverse=accounts", "label:str:120", "endpoint:str:255:null",
    "credentials:secretjson:null", "capabilities:json:null",
    "status:enum:active,disabled,error:default=active", "last_health_at:ts:null", "last_health_message:text:null",
], hidden=("credentials",), audit=True)
T("Providers", 4002, "locations", "Location", [
    "code:str:16:unique", "city:str:120", "country_code:country",
    "region:enum:asia,europe,north-america,south-america,oceania,africa,middle-east",
    "lat:dec:9,6", "lon:dec:9,6", "status:enum:live,coming_soon,retired:default=coming_soon", "sort:int:default=0",
], checks=("lat BETWEEN -90 AND 90", "lon BETWEEN -180 AND 180"))
T("Providers", 4003, "provider_account_location", "ProviderAccountLocation", [
    "provider_account_id:fk:provider_accounts:cascade", "location_id:fk:locations:cascade",
], uniques=(("provider_account_id", "location_id"),), timestamps=False, pk="none")

# ───────────────────────── Catalog (005000) ─────────────────────────
T("Catalog", 5000, "product_groups", "ProductGroup", [
    "slug:str:80:unique", "name:str:120", "description:text:null", "sort:int:default=0", "visible:bool:default=true",
])
T("Catalog", 5001, "products", "Product", [
    "product_group_id:fk:product_groups:setnull:null", "slug:str:80:unique", "name:str:120",
    "kind:enum:hosting,server,domain,email,addon,service", "summary:str:300", "description:text:null",
    "status:enum:draft,active,retired:default=draft", "requires_domain:bool:default=false",
    "provisioning_type:str:40:null", "sort:int:default=0",
], audit=True)
T("Catalog", 5002, "plans", "Plan", [
    "product_id:fk:products:restrict", "slug:str:80", "name:str:120", "tagline:str:160:null",
    "featured:bool:default=false", "availability:enum:available,limited,sold_out,quote:default=available",
    "specs:json", "features:json", "status:enum:draft,active,retired:default=draft", "sort:int:default=0",
], uniques=(("product_id", "slug"),), audit=True)
T("Catalog", 5003, "configurable_options", "ConfigurableOption", [
    "product_id:fk:products:cascade:inverse=options", "key:str:64", "label:str:120",
    "type:enum:select,quantity,boolean", "required:bool:default=false", "sort:int:default=0",
], uniques=(("product_id", "key"),))
T("Catalog", 5004, "configurable_option_values", "ConfigurableOptionValue", [
    "configurable_option_id:fk:configurable_options:cascade:inverse=values", "value:str:120", "label:str:160", "sort:int:default=0",
], uniques=(("configurable_option_id", "value"),))

# ───────────────────────── Pricing (006000) ─────────────────────────
T("Pricing", 6000, "exchange_rates", "ExchangeRate", [
    "base_currency:currency", "quote_currency:currency", "rate:dec:18,8", "source:str:64", "fetched_at:ts",
], uniques=(("base_currency", "quote_currency", "fetched_at"),), checks=("rate > 0", "base_currency <> quote_currency"))
T("Pricing", 6001, "plan_prices", "PlanPrice", [
    "plan_id:fk:plans:restrict:inverse=prices", "cycle:enum:" + CYCLES, "currency:currency",
    "amount:money", "setup_fee:money:default=0", "regular_amount:money:null",
    "effective_from:ts", "effective_to:ts:null",
], uniques=(("plan_id", "cycle", "currency", "effective_from"),),
   checks=("effective_to IS NULL OR effective_to > effective_from", "regular_amount IS NULL OR regular_amount >= amount"), audit=True)
T("Pricing", 6002, "option_prices", "OptionPrice", [
    "configurable_option_value_id:fk:configurable_option_values:cascade", "cycle:enum:" + CYCLES,
    "currency:currency", "amount:money",
], uniques=(("configurable_option_value_id", "cycle", "currency"),))
T("Pricing", 6003, "tax_rates", "TaxRate", [
    "country_code:country", "region:str:120:null", "name:str:120", "rate_percent:dec:7,4",
    "inclusive:bool:default=false", "applies_to:json:null", "effective_from:date", "effective_to:date:null",
    "active:bool:default=true",
], checks=("rate_percent >= 0 AND rate_percent <= 100",), audit=True)
T("Pricing", 6004, "coupons", "Coupon", [
    "code:citext:unique", "type:enum:percent,fixed", "value:dec:19,4", "currency:currency:null",
    "applies_to:json:null", "first_cycle_only:bool:default=true", "max_redemptions:int:null",
    "per_customer_limit:int:null", "starts_at:ts:null", "ends_at:ts:null", "active:bool:default=true",
], checks=("value > 0", "type <> 'percent' OR value <= 100", "type <> 'fixed' OR currency IS NOT NULL"), audit=True)

# ───────────────────────── Provisioning (007000) ─────────────────────────
T("Provisioning", 7000, "plan_provider_mappings", "PlanProviderMapping", [
    "plan_id:fk:plans:cascade", "provider_account_id:fk:provider_accounts:restrict", "location_id:fk:locations:restrict:null",
    "upstream_ref:str:120", "priority:smallint:default=100", "active:bool:default=true",
], uniques=(("plan_id", "provider_account_id", "location_id"),))
T("Provisioning", 7001, "services", "Service", [
    "organization_id:fk:organizations:restrict", "product_id:fk:products:restrict", "plan_id:fk:plans:restrict",
    "provider_account_id:fk:provider_accounts:restrict:null", "location_id:fk:locations:restrict:null",
    "status:enum:pending,provisioning,active,suspended,terminated,cancelled,failed:default=pending",
    "suspension_reason:enum:overdue,abuse,customer_request,admin:null", "provider_ref:str:191:null", "label:str:160:null",
    "activated_at:ts:null", "suspended_at:ts:null", "terminated_at:ts:null", "cancel_requested_at:ts:null",
], indexes=(("organization_id", "status"),), checks=("status <> 'suspended' OR suspension_reason IS NOT NULL",), audit=True)
T("Provisioning", 7002, "provisioning_jobs", "ProvisioningJob", [
    "service_id:fk:services:restrict:inverse=provisioningJobs",
    "action:enum:create,suspend,unsuspend,terminate,reinstall,resize,power,sync",
    "status:enum:queued,running,succeeded,failed,retrying,dead:default=queued", "attempts:smallint:default=0",
    "idempotency_key:str:120:unique", "request:json:null", "response:json:null", "error:text:null",
    "requested_by:morph:null", "started_at:ts:null", "finished_at:ts:null",
], indexes=(("status",),))

# ───────────────────────── Domains (008000) ─────────────────────────
T("Domains", 8000, "tlds", "Tld", [
    "tld:str:63:unique", "registry:str:120:null", "privacy_available:bool:default=false", "manual:bool:default=false",
    "min_years:smallint:default=1", "max_years:smallint:default=10", "active:bool:default=true", "sort:int:default=0",
], checks=("tld LIKE '.%'", "min_years >= 1 AND max_years >= min_years"))
T("Domains", 8001, "tld_prices", "TldPrice", [
    "tld_id:fk:tlds:cascade:inverse=prices", "currency:currency", "action:enum:register,renew,transfer,restore",
    "years:smallint:default=1", "amount:money", "cost:money:null", "promo:bool:default=false",
], uniques=(("tld_id", "currency", "action", "years"),), audit=True)
T("Domains", 8002, "domains", "Domain", [
    "service_id:fk:services:restrict:unique", "organization_id:fk:organizations:restrict", "fqdn:citext:unique",
    "tld_id:fk:tlds:restrict", "registrar_ref:str:120:null",
    "status:enum:pending_registration,active,expiring,expired,redemption,pending_delete,transferred_out,pending_transfer_in:default=pending_registration",
    "registered_at:ts:null", "expires_at:ts:null", "auto_renew:bool:default=true", "locked:bool:default=true",
    "privacy:bool:default=false", "nameservers:json:null",
], indexes=(("expires_at",),), audit=True)
T("Domains", 8003, "domain_contacts", "DomainContact", [
    "domain_id:fk:domains:cascade:inverse=contacts", "role:enum:registrant,admin,tech,billing", "name:str:160",
    "organization:str:200:null", "email:citext", "phone:str:32", "line1:str:200", "city:str:120",
    "region:str:120:null", "postal_code:str:20:null", "country_code:country",
], uniques=(("domain_id", "role"),))
T("Domains", 8004, "dns_zones", "DnsZone", [
    "organization_id:fk:organizations:restrict", "domain_id:fk:domains:setnull:null:inverse=zones", "name:citext:unique",
    "provider_account_id:fk:provider_accounts:restrict:null", "status:enum:active,pending,disabled:default=pending",
])
T("Domains", 8005, "dns_records", "DnsRecord", [
    "dns_zone_id:fk:dns_zones:cascade:inverse=records", "type:enum:A,AAAA,CNAME,MX,TXT,NS,SRV,CAA",
    "name:str:255", "content:text", "ttl:int:default=3600", "priority:int:null",
], checks=("ttl BETWEEN 60 AND 604800",))

# ───────────────────────── Hosting / Servers / GPU / Email (0081xx–0084xx) ─────────────────────────
T("Hosting", 8100, "hosting_accounts", "HostingAccount", [
    "service_id:fk:services:restrict:unique", "panel_username:str:32", "primary_domain:citext",
    "server_ref:str:120:null", "package_ref:str:120:null", "disk_limit_mb:int:null", "bandwidth_limit_mb:bigint:null",
    "usage:json:null", "usage_synced_at:ts:null",
])
T("Servers", 8200, "os_templates", "OsTemplate", [
    "provider_account_id:fk:provider_accounts:cascade:null", "slug:str:80", "name:str:120",
    "family:enum:linux,windows,app", "version:str:40:null", "active:bool:default=true",
], uniques=(("provider_account_id", "slug"),))
T("Servers", 8201, "servers", "Server", [
    "service_id:fk:services:restrict:unique", "hostname:str:253", "os_template_id:fk:os_templates:restrict:null",
    "virtualization:enum:kvm,vds,dedicated", "vcpu:smallint", "ram_mb:int", "disk_gb:int",
    "power_state:enum:running,stopped,unknown:default=unknown", "console_available:bool:default=false",
    "root_password_delivered_at:ts:null",
], checks=("vcpu > 0", "ram_mb > 0", "disk_gb > 0"))
T("Servers", 8202, "server_ip_addresses", "ServerIpAddress", [
    "server_id:fk:servers:cascade:inverse=ipAddresses", "address:ip:unique", "version:smallint",
    "is_primary:bool:default=false", "rdns:str:253:null",
], checks=("version IN (4, 6)",))
T("Gpu", 8300, "gpu_models", "GpuModel", [
    "slug:str:80:unique", "vendor:str:60", "name:str:120", "memory_gb:smallint", "active:bool:default=true",
], checks=("memory_gb > 0",))
T("Gpu", 8301, "gpu_allocations", "GpuAllocation", [
    "server_id:fk:servers:cascade", "gpu_model_id:fk:gpu_models:restrict:inverse=allocations", "count:smallint",
], uniques=(("server_id", "gpu_model_id"),), checks=("count > 0",))
T("EmailServices", 8400, "mail_domains", "MailDomain", [
    "service_id:fk:services:restrict", "organization_id:fk:organizations:restrict", "domain:citext:unique",
    "dkim_selector:str:63:null", "dkim_public_key:text:null",
    "spf_status:enum:unknown,ok,missing,invalid:default=unknown", "dkim_status:enum:unknown,ok,missing,invalid:default=unknown",
    "dmarc_status:enum:unknown,ok,missing,invalid:default=unknown", "verified_at:ts:null",
])
T("EmailServices", 8401, "mailboxes", "Mailbox", [
    "mail_domain_id:fk:mail_domains:cascade:inverse=mailboxes", "local_part:citext", "quota_mb:int",
    "status:enum:active,suspended:default=active",
], uniques=(("mail_domain_id", "local_part"),), checks=("quota_mb > 0",))
T("EmailServices", 8402, "mail_aliases", "MailAlias", [
    "mail_domain_id:fk:mail_domains:cascade:inverse=aliases", "source:citext", "destinations:json",
], uniques=(("mail_domain_id", "source"),))

# ───────────────────────── Orders (009000) ─────────────────────────
T("Orders", 9000, "carts", "Cart", [
    "organization_id:fk:organizations:cascade:null", "user_id:fk:users:cascade:null",
    "session_token_hash:str:64:null:unique", "currency:currency", "expires_at:ts",
], hidden=("session_token_hash",))
T("Orders", 9001, "cart_items", "CartItem", [
    "cart_id:fk:carts:cascade:inverse=items", "plan_price_id:fk:plan_prices:restrict", "domain:citext:null",
    "config:json:null", "quantity:smallint:default=1",
], checks=("quantity > 0",))
T("Orders", 9002, "orders", "Order", [
    "number:str:32:unique", "organization_id:fk:organizations:restrict", "placed_by:fk:users:restrict",
    "status:enum:draft,awaiting_payment,payment_verified,fraud_review,provisioning,provisioning_failed,completed,cancelled,refunded:default=draft",
    "currency:currency", "subtotal:money", "discount_total:money:default=0", "tax_total:money:default=0", "total:money",
    "coupon_id:fk:coupons:restrict:null", "idempotency_key:str:120:unique", "fraud_score:smallint:null",
    "ip:ip:null", "user_agent:str:500:null", "placed_at:ts:null",
], indexes=(("organization_id", "status"),), checks=("total = subtotal - discount_total + tax_total", "fraud_score IS NULL OR fraud_score BETWEEN 0 AND 100"), audit=True)
T("Orders", 9003, "order_items", "OrderItem", [
    "order_id:fk:orders:cascade:inverse=items", "plan_price_id:fk:plan_prices:restrict",
    "service_id:fk:services:restrict:null", "description:str:300", "config:json:null", "quantity:smallint:default=1",
    "currency:currency", "unit_amount:money", "setup_fee:money:default=0", "discount:money:default=0",
    "tax:money:default=0", "total:money",
], checks=("quantity > 0",))
T("Orders", 9004, "order_status_history", "OrderStatusHistory", [
    "order_id:fk:orders:cascade:inverse=statusHistory", "from_status:str:32:null", "to_status:str:32",
    "actor:morph:null", "reason:text:null",
], append_only=True)
T("Orders", 9005, "coupon_redemptions", "CouponRedemption", [
    "coupon_id:fk:coupons:restrict", "order_id:fk:orders:cascade:inverse=couponRedemptions",
    "organization_id:fk:organizations:restrict", "currency:currency", "amount:money",
], uniques=(("coupon_id", "order_id"),))

# ───────────────────────── Wallets (010000) ─────────────────────────
T("Wallets", 10000, "wallets", "Wallet", [
    "organization_id:fk:organizations:restrict", "currency:currency",
    "balance:money:signed:default=0", "status:enum:active,frozen:default=active",
], uniques=(("organization_id", "currency"),), audit=True)

# ───────────────────────── Subscriptions (010500) ─────────────────────────
T("Subscriptions", 10500, "subscriptions", "Subscription", [
    "service_id:fk:services:restrict:unique", "organization_id:fk:organizations:restrict",
    "plan_price_id:fk:plan_prices:restrict", "cycle:enum:" + CYCLES, "currency:currency", "amount:money",
    "status:enum:trialing,active,past_due,suspended,cancelled,expired:default=active",
    "current_period_start:ts", "current_period_end:ts", "next_due_at:ts", "auto_renew:bool:default=true",
    "cancel_at:ts:null", "cancelled_at:ts:null",
], indexes=(("status", "next_due_at"),), checks=("current_period_end > current_period_start",), audit=True)
T("Subscriptions", 10501, "subscription_events", "SubscriptionEvent", [
    "subscription_id:fk:subscriptions:cascade:inverse=events", "type:str:64", "payload:json:null",
], append_only=True)

# ───────────────────────── Billing (011000) ─────────────────────────
T("Billing", 11000, "billing_entities", "BillingEntity", [
    "name:str:160", "legal_name:str:200", "tax_number:str:64:null", "country_code:country",
    "address:json", "invoice_prefix:str:12:unique", "active:bool:default=true",
], audit=True)
T("Billing", 11001, "invoice_sequences", "InvoiceSequence", [
    "billing_entity_id:fk:billing_entities:restrict", "year:smallint", "last_number:int:default=0",
], uniques=(("billing_entity_id", "year"),), checks=("last_number >= 0",))
T("Billing", 11002, "invoices", "Invoice", [
    "billing_entity_id:fk:billing_entities:restrict", "organization_id:fk:organizations:restrict",
    "number:str:40:null:unique",
    "status:enum:draft,unpaid,partially_paid,paid,overdue,void,refunded:default=draft",
    "currency:currency", "fx_rate:dec:18,8:null", "subtotal:money", "tax_total:money:default=0", "total:money",
    "amount_paid:money:default=0", "order_id:fk:orders:restrict:null", "subscription_id:fk:subscriptions:restrict:null",
    "billing_address:json:null", "issued_at:ts:null", "due_at:ts:null", "paid_at:ts:null", "voided_at:ts:null",
    "pdf_path:str:500:null",
], indexes=(("organization_id", "status"), ("status", "due_at")),
   checks=("total = subtotal + tax_total", "amount_paid <= total", "status = 'draft' OR number IS NOT NULL"), audit=True)
T("Billing", 11003, "invoice_lines", "InvoiceLine", [
    "invoice_id:fk:invoices:cascade:inverse=lines", "service_id:fk:services:restrict:null", "description:str:300",
    "period_start:ts:null", "period_end:ts:null", "quantity:dec:12,4:default=1", "currency:currency",
    "unit_amount:money", "tax_rate_percent:dec:7,4:default=0", "tax_amount:money:default=0", "total:money",
], checks=("quantity > 0",))
T("Billing", 11004, "credit_notes", "CreditNote", [
    "invoice_id:fk:invoices:restrict:inverse=creditNotes", "number:str:40:unique", "reason:text", "currency:currency",
    "total:money", "issued_at:ts", "created_by:fk:staff_users:restrict",
], audit=True)
T("Billing", 11005, "ledger_accounts", "LedgerAccount", [
    "code:str:16:unique", "name:str:120", "type:enum:asset,liability,equity,revenue,expense",
    "currency:currency:null", "is_system:bool:default=false",
])
T("Billing", 11006, "ledger_transactions", "LedgerTransaction", [
    "type:str:48", "reference:morph:null", "organization_id:fk:organizations:restrict:null", "currency:currency",
    "description:str:300", "occurred_at:ts", "idempotency_key:str:120:unique", "created_by:morph:null",
], append_only=True)
T("Billing", 11007, "ledger_entries", "LedgerEntry", [
    "ledger_transaction_id:fk:ledger_transactions:restrict:inverse=entries", "ledger_account_id:fk:ledger_accounts:restrict:inverse=entries",
    "organization_id:fk:organizations:restrict:null", "wallet_id:fk:wallets:restrict:null:inverse=entries", "currency:currency",
    "debit:money:default=0", "credit:money:default=0",
], indexes=(("ledger_account_id", "currency"), ("organization_id",)),
   checks=("(debit = 0) <> (credit = 0)",), append_only=True)

# ───────────────────────── Payments (013000) ─────────────────────────
T("Payments", 13000, "payment_gateways", "PaymentGateway", [
    "code:str:40:unique", "name:str:120", "driver:str:64", "enabled:bool:default=false",
    "supports_refunds:bool:default=false", "supports_tokenization:bool:default=false", "currencies:json",
    "config:secretjson:null", "sort:int:default=0",
], hidden=("config",), audit=True)
T("Payments", 13001, "payments", "Payment", [
    "organization_id:fk:organizations:restrict", "payment_gateway_id:fk:payment_gateways:restrict",
    "gateway_txn_id:str:191:null",
    "status:enum:initiated,pending,succeeded,failed,refunded,partially_refunded,disputed,cancelled:default=initiated",
    "currency:currency", "amount:money", "fee:money:null", "method:str:64:null", "idempotency_key:str:120:unique",
    "raw_payload:json:null", "verified_at:ts:null", "failure_reason:text:null", "initiated_by:fk:users:setnull:null",
], uniques=(("payment_gateway_id", "gateway_txn_id"),), indexes=(("organization_id", "status"),),
   checks=("amount > 0", "status <> 'succeeded' OR verified_at IS NOT NULL"), audit=True)
T("Payments", 13002, "payment_allocations", "PaymentAllocation", [
    "payment_id:fk:payments:restrict:inverse=allocations", "invoice_id:fk:invoices:restrict", "currency:currency", "amount:money",
], uniques=(("payment_id", "invoice_id"),), checks=("amount > 0",))
T("Payments", 13003, "refunds", "Refund", [
    "payment_id:fk:payments:restrict:inverse=refunds", "currency:currency", "amount:money",
    "status:enum:requested,approved,processing,succeeded,failed,rejected:default=requested", "reason:text",
    "gateway_ref:str:191:null", "requested_by:morph:null", "approved_by:fk:staff_users:restrict:null",
    "approved_at:ts:null", "processed_at:ts:null",
], checks=("amount > 0", "status NOT IN ('processing','succeeded') OR approved_by IS NOT NULL"), audit=True)
T("Payments", 13004, "gateway_webhook_events", "GatewayWebhookEvent", [
    "payment_gateway_id:fk:payment_gateways:restrict", "event_id:str:191", "signature_valid:bool",
    "payload:json", "received_at:ts", "processed_at:ts:null", "processing_error:text:null",
], uniques=(("payment_gateway_id", "event_id"),))
T("Payments", 13005, "reconciliation_runs", "ReconciliationRun", [
    "payment_gateway_id:fk:payment_gateways:restrict", "statement_date:date",
    "status:enum:running,completed,failed:default=running", "matched_count:int:default=0", "unmatched_count:int:default=0",
    "started_by:fk:staff_users:restrict:null",
], uniques=(("payment_gateway_id", "statement_date"),))
T("Payments", 13006, "reconciliation_items", "ReconciliationItem", [
    "reconciliation_run_id:fk:reconciliation_runs:cascade:inverse=items", "payment_id:fk:payments:restrict:null",
    "gateway_txn_id:str:191", "currency:currency", "amount:money",
    "result:enum:matched,missing_local,missing_gateway,amount_mismatch", "resolved_at:ts:null",
    "resolved_by:fk:staff_users:restrict:null",
])

# ───────────────────────── Support (014000) ─────────────────────────
T("Support", 14000, "support_departments", "SupportDepartment", [
    "slug:str:40:unique", "name:str:120", "email:citext:null", "active:bool:default=true", "sort:int:default=0",
])
T("Support", 14001, "sla_policies", "SlaPolicy", [
    "name:str:120", "priority:enum:low,normal,high,urgent:unique", "first_response_minutes:int", "resolution_minutes:int",
], checks=("first_response_minutes > 0", "resolution_minutes >= first_response_minutes"))
T("Support", 14002, "tickets", "Ticket", [
    "number:str:24:unique", "organization_id:fk:organizations:restrict:null", "opened_by:fk:users:setnull:null",
    "department_id:fk:support_departments:restrict", "service_id:fk:services:restrict:null", "subject:str:200",
    "status:enum:open,awaiting_customer,awaiting_staff,on_hold,resolved,closed:default=open",
    "priority:enum:low,normal,high,urgent:default=normal", "channel:enum:portal,email,chat,phone,web_form:default=portal",
    "assigned_to:fk:staff_users:setnull:null", "sla_policy_id:fk:sla_policies:restrict:null",
    "first_response_due_at:ts:null", "resolution_due_at:ts:null", "first_responded_at:ts:null",
    "resolved_at:ts:null", "closed_at:ts:null",
], indexes=(("status", "priority"), ("organization_id",)), audit=True)
T("Support", 14003, "ticket_messages", "TicketMessage", [
    "ticket_id:fk:tickets:cascade:inverse=messages", "author:morph:null", "body:text", "internal:bool:default=false",
])
T("Support", 14004, "ticket_attachments", "TicketAttachment", [
    "ticket_message_id:fk:ticket_messages:cascade:inverse=attachments", "disk:str:32", "path:str:500",
    "original_name:str:255", "mime:str:127", "size:bigint", "scan_result:enum:pending,clean,infected:default=pending",
    "scanned_at:ts:null",
], checks=("size > 0",))
T("Support", 14005, "canned_responses", "CannedResponse", [
    "department_id:fk:support_departments:cascade:null", "title:str:160", "body:text", "created_by:fk:staff_users:restrict",
])

# ───────────────────────── CMS (015000) ─────────────────────────
T("Cms", 15000, "cms_pages", "CmsPage", [
    "slug:str:120:unique", "title:str:200", "body_md:text", "status:enum:draft,published:default=draft",
    "version:str:32", "effective_date:date:null", "published_at:ts:null", "seo:json:null",
    "updated_by:fk:staff_users:setnull:null",
], checks=("status <> 'published' OR published_at IS NOT NULL",), audit=True)
T("Cms", 15001, "post_categories", "PostCategory", ["slug:str:80:unique", "name:str:120"])
T("Cms", 15002, "posts", "Post", [
    "post_category_id:fk:post_categories:restrict", "slug:str:160:unique", "title:str:200", "excerpt:str:400",
    "body_md:text", "author_name:str:120", "status:enum:draft,scheduled,published:default=draft",
    "published_at:ts:null", "reading_minutes:smallint:default=1", "seo:json:null",
], indexes=(("status", "published_at"),), checks=("status = 'draft' OR published_at IS NOT NULL",))
T("Cms", 15003, "kb_categories", "KbCategory", [
    "slug:str:80:unique", "name:str:120", "description:str:300", "sort:int:default=0",
])
T("Cms", 15004, "kb_articles", "KbArticle", [
    "kb_category_id:fk:kb_categories:restrict:inverse=articles", "slug:str:160:unique", "title:str:200",
    "summary:str:300", "body_md:text", "status:enum:draft,published:default=draft", "published_at:ts:null", "sort:int:default=0",
])
T("Cms", 15005, "faqs", "Faq", [
    "scope:str:64:index", "question:str:300", "answer_md:text", "sort:int:default=0", "published:bool:default=true",
])
T("Cms", 15006, "testimonials", "Testimonial", [
    "quote:text", "author_name:str:120", "author_title:str:120:null", "company:str:160:null",
    "source_url:str:500:null", "organization_id:fk:organizations:setnull:null",
    "consent_recorded_at:ts:null", "consent_evidence_path:str:500:null", "published:bool:default=false", "sort:int:default=0",
], checks=("NOT published OR (consent_recorded_at IS NOT NULL AND consent_evidence_path IS NOT NULL)",), audit=True)
T("Cms", 15007, "media_assets", "MediaAsset", [
    "disk:str:32", "path:str:500", "mime:str:127", "size:bigint", "alt_text:str:300:null",
    "uploaded_by:fk:staff_users:setnull:null",
], uniques=(("disk", "path"),))
T("Cms", 15008, "redirects", "Redirect", [
    "from_path:str:500:unique", "to_path:str:500", "status_code:smallint:default=301", "hits:bigint:default=0",
], checks=("status_code IN (301, 302, 307, 308)", "from_path <> to_path"))

# ───────────────────────── Marketing (016000) ─────────────────────────
T("Marketing", 16000, "leads", "Lead", [
    "reference:str:32:unique", "name:str:120", "email:citext", "company:str:160:null",
    "topic:enum:sales,enterprise,support,billing,partnership,abuse", "message:text",
    "status:enum:new,contacted,qualified,won,lost,spam:default=new", "source_ip:ip:null", "user_agent:str:500:null",
    "utm:json:null", "assigned_to:fk:staff_users:setnull:null", "ticket_id:fk:tickets:setnull:null",
], indexes=(("status", "topic"),))
T("Marketing", 16001, "campaigns", "Campaign", [
    "slug:str:80:unique", "name:str:160", "channel:str:40", "starts_at:ts:null", "ends_at:ts:null",
    "currency:currency:null", "budget:money:null",
], checks=("budget IS NULL OR currency IS NOT NULL",))
T("Marketing", 16002, "attribution_touches", "AttributionTouch", [
    "organization_id:fk:organizations:cascade:null", "user_id:fk:users:cascade:null", "campaign_id:fk:campaigns:setnull:null",
    "utm_source:str:120:null", "utm_medium:str:120:null", "utm_campaign:str:120:null", "utm_term:str:120:null",
    "utm_content:str:120:null", "landing_path:str:500:null", "referrer:str:500:null", "occurred_at:ts",
], append_only=True)
T("Marketing", 16003, "newsletter_subscriptions", "NewsletterSubscription", [
    "email:citext:unique", "status:enum:pending,subscribed,unsubscribed:default=pending", "consent_at:ts",
    "confirmed_at:ts:null", "unsubscribed_at:ts:null",
])

# ───────────────────────── Affiliates (017000) ─────────────────────────
T("Affiliates", 17000, "affiliates", "Affiliate", [
    "organization_id:fk:organizations:restrict:unique", "code:str:32:unique",
    "status:enum:pending,active,suspended:default=pending", "commission_rate_percent:dec:7,4", "currency:currency",
    "payout_details:secretjson:null",
], hidden=("payout_details",), checks=("commission_rate_percent BETWEEN 0 AND 100",), audit=True)
T("Affiliates", 17001, "referral_clicks", "ReferralClick", [
    "affiliate_id:fk:affiliates:cascade:inverse=clicks", "landing_path:str:500:null", "ip_hash:str:64",
    "user_agent:str:500:null", "clicked_at:ts",
], append_only=True, timestamps=False)
T("Affiliates", 17002, "referrals", "Referral", [
    "affiliate_id:fk:affiliates:restrict:inverse=referrals", "referred_organization_id:fk:organizations:restrict:unique",
    "first_order_id:fk:orders:setnull:null",
])
T("Affiliates", 17003, "affiliate_payouts", "AffiliatePayout", [
    "affiliate_id:fk:affiliates:restrict:inverse=payouts", "currency:currency", "amount:money",
    "status:enum:requested,approved,paid,rejected:default=requested", "reference:str:120:null", "paid_at:ts:null",
], checks=("amount > 0",), audit=True)
T("Affiliates", 17004, "commissions", "Commission", [
    "affiliate_id:fk:affiliates:restrict:inverse=commissions", "referral_id:fk:referrals:restrict:inverse=commissions",
    "order_id:fk:orders:restrict", "invoice_id:fk:invoices:restrict:null", "currency:currency", "amount:money",
    "status:enum:pending,approved,paid,reversed:default=pending", "approved_at:ts:null",
    "affiliate_payout_id:fk:affiliate_payouts:restrict:null:inverse=commissions",
], uniques=(("referral_id", "order_id"),), checks=("status <> 'paid' OR affiliate_payout_id IS NOT NULL",))

# ───────────────────────── Analytics (018000) ─────────────────────────
T("Analytics", 18000, "daily_metrics", "DailyMetric", [
    "date:date", "metric:str:64", "dimension_key:str:64:default=all", "dimensions:json:null", "value:dec:20,4",
], uniques=(("date", "metric", "dimension_key"),))
# usage_samples is range-partitioned by month: created in raw SQL (see generator RAW_TABLES).

# ───────────────────────── AI (019000) ─────────────────────────
T("Ai", 19000, "ai_conversations", "AiConversation", [
    "organization_id:fk:organizations:cascade:null", "user_id:fk:users:cascade:null",
    "staff_user_id:fk:staff_users:cascade:null", "channel:enum:portal,admin,website",
    "status:enum:open,handed_off,closed:default=open", "model:str:80", "title:str:200:null",
], checks=("num_nonnulls(user_id, staff_user_id) <= 1",))
T("Ai", 19001, "ai_messages", "AiMessage", [
    "ai_conversation_id:fk:ai_conversations:cascade:inverse=messages", "role:enum:user,assistant,tool,system",
    "content:text", "tokens_in:int:null", "tokens_out:int:null",
])
T("Ai", 19002, "ai_tool_calls", "AiToolCall", [
    "ai_message_id:fk:ai_messages:cascade:inverse=toolCalls", "tool:str:80", "arguments:json", "result:json:null",
    "status:enum:proposed,confirmed,executed,rejected,failed:default=proposed", "requires_confirmation:bool:default=true",
    "confirmed_by:morph:null", "confirmed_at:ts:null", "executed_at:ts:null",
], checks=("status <> 'executed' OR NOT requires_confirmation OR confirmed_at IS NOT NULL",), audit=True)
T("Ai", 19003, "ai_feedback", "AiFeedback", [
    "ai_message_id:fk:ai_messages:cascade:inverse=feedback", "rating:smallint", "comment:text:null",
], checks=("rating IN (-1, 1)",))

# ───────────────────────── Security (020000) ─────────────────────────
T("Security", 20000, "login_attempts", "LoginAttempt", [
    "guard:enum:customer,staff", "email:citext", "ip:ip", "user_agent:str:500:null", "succeeded:bool",
    "failure_reason:str:64:null", "attempted_at:ts",
], indexes=(("email", "attempted_at"), ("ip", "attempted_at")), append_only=True, timestamps=False)
T("Security", 20001, "security_events", "SecurityEvent", [
    "actor:morph:null", "type:str:64", "severity:enum:info,warning,critical:default=info", "ip:ip:null",
    "user_agent:str:500:null", "context:json:null",
], indexes=(("type", "created_at"),), append_only=True)
T("Security", 20002, "ip_blocks", "IpBlock", [
    "cidr:cidr:unique", "reason:str:300", "expires_at:ts:null", "created_by:fk:staff_users:setnull:null",
], audit=True)
T("Security", 20003, "abuse_reports", "AbuseReport", [
    "service_id:fk:services:setnull:null", "reporter_email:citext", "category:enum:spam,phishing,malware,copyright,other",
    "description:text", "evidence:json:null", "status:enum:received,investigating,actioned,dismissed:default=received",
    "handled_by:fk:staff_users:setnull:null", "ticket_id:fk:tickets:setnull:null", "resolved_at:ts:null",
], audit=True)

# ───────────────────────── Administration (021000) ─────────────────────────
T("Administration", 21000, "settings", "Setting", [
    "group:str:64", "key:str:120", "value:json:null", "secret_value:secret:null", "is_secret:bool:default=false",
    "updated_by:fk:staff_users:setnull:null",
], uniques=(("group", "key"),), hidden=("secret_value",), audit=True)
T("Administration", 21001, "feature_flags", "FeatureFlag", [
    "key:str:80:unique", "enabled:bool:default=false", "rules:json:null", "description:str:300:null",
], audit=True)
T("Administration", 21002, "announcements", "Announcement", [
    "title:str:200", "body_md:text", "level:enum:info,maintenance,incident:default=info", "starts_at:ts",
    "ends_at:ts:null", "published:bool:default=false",
], checks=("ends_at IS NULL OR ends_at > starts_at",))
T("Administration", 21003, "notification_templates", "NotificationTemplate", [
    "key:str:80", "channel:enum:mail,sms,database", "locale:str:10:default=en", "subject:str:200:null",
    "body:text", "active:bool:default=true",
], uniques=(("key", "channel", "locale"),), audit=True)
T("Administration", 21004, "data_export_requests", "DataExportRequest", [
    "user_id:fk:users:cascade", "status:enum:requested,processing,ready,expired,failed:default=requested",
    "path:str:500:null", "expires_at:ts:null",
])
