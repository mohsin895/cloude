// Demo CMS content for the development API. In production all of this lives in the Laravel CMS
// (admin → Content). Legal pages are DRAFTS for Nelsis Limited's lawyers and say so on the page.

const f = (id, question, answer_md) => ({ id, question, answer_md });

export const faqs = {
  home: [
    f("h1", "Can I pay in Bangladeshi taka?", "Yes. Prices are shown in BDT and invoices can be paid with supported Bangladeshi payment methods or bank transfer. USD pricing is available for international customers."),
    f("h2", "How quickly is my service activated?", "Hosting and VPS orders are provisioned automatically as soon as your payment is verified by the payment provider. Dedicated, GPU and custom servers show an estimated delivery time at checkout, and custom builds are quoted before you pay."),
    f("h3", "Do you offer free website migration?", "Business and Cloud Hosting plans include migration of existing sites by our team. For other plans, our knowledge base has step-by-step guides and support can help."),
    f("h4", "Is SSL included?", "Every hosting plan includes free, automatically renewed SSL certificates for all your domains. Organisation-validated and wildcard certificates are available separately."),
    f("h5", "Can I upgrade later?", "Yes. Hosting and VPS plans can be upgraded from the dashboard. You pay the prorated difference for the rest of your billing period."),
    f("h6", "What is your refund policy?", "Refund terms are set out in our [Refund Policy](/legal/refund-policy). Domain registrations and some third-party licences are non-refundable once processed by the registry or vendor."),
  ],
  general: [
    f("g1", "How do I contact support?", "Open a ticket from your customer portal or use the [contact page](/contact). Include the service name so we can find it quickly."),
    f("g2", "Which payment methods do you accept?", "Supported Bangladeshi payment gateways, mobile financial services, bank transfer and, where available, international cards. The methods available to you are shown at checkout."),
  ],
  "shared-hosting": [
    f("sh1", "How many websites can I host?", "Each plan lists the number of websites it includes. You can add more by upgrading to a larger plan at any time."),
    f("sh2", "Is a domain included?", "Some yearly plans include a free domain for the first year; this is shown on the plan. You can also use a domain registered elsewhere."),
    f("sh3", "Can I install WordPress?", "Yes, from the one-click installer in the control panel."),
  ],
  "wordpress-hosting": [
    f("wp1", "Will you update my plugins automatically?", "No. WordPress core security updates are automatic; plugin and theme updates stay under your control because they can change how your site behaves. A snapshot is taken before updates you run from our dashboard."),
    f("wp2", "What are PHP workers?", "PHP workers handle uncached requests at the same time, such as checkouts and admin pages. Stores and membership sites need more of them than brochure sites."),
    f("wp3", "Can I move an existing WordPress site?", "Yes. Use our migration plugin guide in the knowledge base, or ask support for help on Business plans."),
  ],
  "cloud-hosting": [
    f("ch1", "How is cloud hosting different from shared hosting?", "Each cloud hosting account has a guaranteed allocation of CPU and memory, isolated from other accounts. On shared hosting, resources are pooled."),
    f("ch2", "Do I need to manage a server?", "No. You get a control panel just like shared hosting; we look after the operating system and server software."),
  ],
  "reseller-hosting": [
    f("rh1", "Will my clients see the NELSIS brand?", "No. The control panel and nameservers can carry your own brand on supported plans."),
    f("rh2", "Who supports my clients?", "You provide first-line support to your clients and can escalate technical issues to our engineers."),
  ],
  "business-hosting": [
    f("bh1", "What does priority support mean?", "Tickets from Business plans are placed ahead of the standard queue."),
    f("bh2", "Is migration really free?", "Yes, for sites moving from another host onto a Business Hosting plan. We will agree a migration window with you."),
  ],
  "vps-hosting": [
    f("vps1", "Which operating systems can I install?", "The available Linux distributions and application images are listed at checkout and in the reinstall menu. They can differ by location."),
    f("vps2", "Is the VPS managed?", "VPS plans are unmanaged: you have full root access and responsibility for the software. Add management, or choose Managed Cloud, if you want our engineers to run it."),
    f("vps3", "Can I upgrade without reinstalling?", "CPU and RAM upgrades apply after a reboot. Disk upgrades depend on the location and are shown in the upgrade dialog."),
  ],
  "vds-hosting": [
    f("vds1", "What exactly is dedicated about a VDS?", "The CPU cores assigned to your VDS are reserved for you and are not shared with other customers' virtual machines. RAM is guaranteed, not overcommitted."),
    f("vds2", "When should I choose a VDS over a VPS?", "When consistent performance matters more than the lowest price: production databases, real-time services and business systems used by many people at once."),
  ],
  "dedicated-servers": [
    f("ds1", "How long does setup take?", "In-stock servers show a delivery estimate at checkout. Custom configurations are quoted with a delivery date."),
    f("ds2", "Can you manage the server for me?", "Yes. Managed options cover OS updates, monitoring and security patching; they are added at checkout or by contacting sales."),
  ],
  "gpu-servers": [
    f("gpu1", "Which GPUs do you offer?", "The GPU model and memory are listed with each configuration, along with live availability. For other models, request a custom build."),
    f("gpu2", "Can I mine cryptocurrency?", "No. Cryptocurrency mining is not permitted under our [Acceptable Use Policy](/legal/acceptable-use-policy)."),
  ],
  "custom-servers": [
    f("cs1", "Do I pay before the quote?", "No. We send a written quote first. You pay only after accepting it, and provisioning starts once the payment is verified."),
    f("cs2", "What if my workload changes?", "Tell us in the quote request. Engineers can suggest configurations that leave room to grow."),
  ],
  "business-email": [
    f("em1", "Can I keep my domain at another registrar?", "Yes. You will need to add the MX, SPF and DKIM records we provide at your DNS provider. Our guide walks through it."),
    f("em2", "Can I migrate my existing mail?", "Yes, over IMAP. Our team can help with larger migrations."),
  ],
  "ssl-certificates": [
    f("ssl1", "Do I need a paid certificate?", "For most sites, no: the free certificates included with hosting are fully trusted by browsers. Paid OV and EV certificates add verified organisation details."),
    f("ssl2", "How long does validation take?", "Domain validation takes minutes. Organisation validation usually takes a few business days, depending on how quickly documents are verified."),
  ],
  cdn: [
    f("cdn1", "Do I have to host with you to use the CDN?", "No. The CDN works with any origin server you point it to."),
    f("cdn2", "Will the CDN cache my admin pages?", "Default rules skip logged-in and admin paths. You can adjust rules for your application."),
  ],
  backup: [
    f("bk1", "Where are backups stored?", "Away from the server they protect, encrypted in transit and at rest."),
    f("bk2", "How do I restore?", "Choose a restore point in the portal and restore a file, a database or the whole system."),
  ],
  "managed-cloud": [
    f("mc1", "What is included in management?", "The scope is agreed in writing during onboarding: typically monitoring, patching, backups and incident response for the agreed systems."),
    f("mc2", "Do I keep access to my servers?", "Yes. You keep full visibility and access unless you choose otherwise."),
  ],
  domains: [
    f("d1", "How long does registration take?", "Most domains are registered within minutes of payment verification. Some country extensions take longer."),
    f("d2", "Is WHOIS privacy included?", "Where the registry allows it, privacy protection is available and shown next to the extension."),
    f("d3", "Can I register .com.bd or .bd domains?", "Yes. These are handled through the national registry and processed manually by our team; you will be guided through the documents required."),
  ],
  "domain-transfer": [
    f("dt1", "Will my website go down during a transfer?", "No, as long as nameservers stay the same. A transfer changes the registrar, not where the domain points."),
    f("dt2", "Does a transfer extend my registration?", "For most extensions, a transfer adds one year to the existing expiry date."),
    f("dt3", "Why is my domain not eligible?", "Common reasons are a lock at the current registrar, registration or transfer in the last 60 days, or an expired domain. The checker tells you which applies."),
  ],
  enterprise: [
    f("en1", "Do you sign custom agreements?", "Yes. Enterprise engagements use a master services agreement and a written SLA."),
    f("en2", "Can you work with our procurement process?", "Yes. We provide quotes, invoices and documentation in the format your procurement team needs."),
  ],
  pricing: [
    f("p1", "Do prices include VAT?", "Prices show whether VAT is included at checkout according to your billing country and the applicable rules."),
    f("p2", "Why is the first term cheaper?", "Where a promotional price applies, the regular renewal price is shown next to it so you know what renewals cost."),
  ],
};

export const posts = [
  {
    slug: "vps-vs-vds-which-to-choose",
    title: "VPS vs VDS: which one should you choose?",
    excerpt: "Both give you root access and your own IP. The difference is what happens to performance when the host is busy.",
    category: "Servers",
    author: "NELSIS Engineering",
    published_at: "2026-12-10",
    updated_at: "2026-12-10",
    reading_minutes: 6,
    body_md: `A **VPS** (virtual private server) and a **VDS** (virtual dedicated server) look the same from the inside: a Linux machine with root access, an IP address and resources listed on the plan. The difference is how the CPU is allocated.

## How a VPS allocates CPU

On a VPS, your virtual CPUs are scheduled across a pool of physical cores that several virtual machines share. Most of the time this is invisible, and it is what makes VPS plans good value. Under sustained load from neighbours, though, your share of CPU time can vary.

## How a VDS allocates CPU

On a VDS, specific physical cores are reserved for your server. Nobody else's workload runs on them, so CPU performance stays consistent whatever the time of day. RAM is guaranteed rather than overcommitted.

## Choose a VPS when

- You run websites, APIs, staging environments or side projects
- Cost matters more than squeezing out the last few percent of consistency
- Your load is bursty rather than constant

## Choose a VDS when

- You run a production database or ERP used by many people at once
- Latency jitter hurts you: game servers, VoIP, trading or real-time APIs
- You want dedicated-server consistency without waiting for hardware

You can compare both side by side on the [Compare Plans](/compare) page.`,
  },
  {
    slug: "email-deliverability-spf-dkim-dmarc",
    title: "Why your business emails land in spam, and the three DNS records that fix it",
    excerpt: "SPF, DKIM and DMARC tell receiving servers your mail is genuine. Here is what each record does.",
    category: "Email",
    author: "NELSIS Support",
    published_at: "2026-12-05",
    updated_at: "2026-12-05",
    reading_minutes: 5,
    body_md: `If customers say your invoices or replies end up in spam, the cause is usually missing or broken authentication records.

## SPF

SPF lists the servers allowed to send mail for your domain. It is a TXT record such as \`v=spf1 include:<provider> ~all\`. Keep one SPF record per domain; two records break it.

## DKIM

DKIM adds a cryptographic signature to every message. The receiving server checks it against a public key in your DNS. If the message was altered on the way, the check fails.

## DMARC

DMARC tells receivers what to do when SPF or DKIM fail, and where to send reports. Start with \`p=none\` to collect reports, then move to \`quarantine\` or \`reject\` once legitimate mail passes.

## Checklist

1. Publish exactly one SPF record
2. Enable DKIM in your mail provider and publish the key
3. Add a DMARC record starting at \`p=none\`
4. Review reports for two weeks, then tighten the policy

If your domain uses NELSIS DNS with Business Email, we publish these records for you.`,
  },
  {
    slug: "choosing-a-server-location",
    title: "How to choose a server location for your users",
    excerpt: "Distance adds latency to every request. Pick a location close to most of your visitors, then use a CDN for the rest.",
    category: "Infrastructure",
    author: "NELSIS Engineering",
    published_at: "2026-11-28",
    updated_at: "2026-11-28",
    reading_minutes: 4,
    body_md: `Every request your visitor makes travels to your server and back. The further away it is, the longer each round trip takes, and a page needs many of them.

## Start with where your users are

Look at your analytics. If most visitors are in one region, host there. A site for customers in Bangladesh and South Asia usually performs best from a nearby Asian location.

## Then think about your data

Some industries have rules about where customer data may be stored. Check your obligations before choosing.

## Use a CDN for everyone else

A CDN caches static files near visitors worldwide, so a single server location can still feel fast to an international audience.

## Measure, do not guess

Test response times from where your users are before and after a move. See our [locations](/data-centers) for what is available.`,
  },
];

export const kb = [
  {
    slug: "getting-started",
    name: "Getting started",
    description: "Your account, first order and the customer portal.",
    articles: [
      { slug: "verify-your-account", title: "Verify your email and secure your account", summary: "Confirm your email address and turn on two-factor authentication.", updated_at: "2026-12-01",
        body_md: `1. Open the verification email we sent when you registered and click the link. It expires after 24 hours; you can request a new one from the portal.\n2. Go to **Account → Security** and choose **Enable two-factor authentication**.\n3. Scan the QR code with an authenticator app and enter the 6-digit code.\n4. Save your recovery codes somewhere safe. Each code works once.\n\nIf you lose access to your authenticator and your recovery codes, contact support from your registered email address.` },
      { slug: "pay-an-invoice", title: "Pay an invoice", summary: "Pay with local payment methods, bank transfer or wallet credit.", updated_at: "2026-12-01",
        body_md: `1. Open **Billing → Invoices** and select the unpaid invoice.\n2. Choose **Pay invoice** and pick a payment method.\n3. You are sent to the payment provider's secure page. NELSIS never sees your card details.\n4. After payment, return to the portal. The invoice is marked paid once the provider confirms the payment to our servers, usually within a minute.\n\n**Bank transfer:** use the reference shown on the invoice and upload your transfer receipt. Our billing team verifies it during business hours.` },
    ],
  },
  {
    slug: "domains-dns",
    name: "Domains and DNS",
    description: "Nameservers, DNS records, transfers and renewals.",
    articles: [
      { slug: "change-nameservers", title: "Point your domain to NELSIS nameservers", summary: "Update nameservers at your registrar so your domain uses NELSIS hosting and DNS.", updated_at: "2026-11-20",
        body_md: `Your welcome email lists the nameservers for your hosting account.\n\n1. Sign in at the registrar where your domain is registered.\n2. Find **Nameservers** or **DNS settings** for the domain.\n3. Choose custom nameservers and enter the NELSIS nameservers exactly as listed.\n4. Save. Changes can take up to 24–48 hours to reach every network, often much less.\n\nIf your domain is registered with NELSIS, go to **Domains → Nameservers** in the portal instead.` },
      { slug: "transfer-a-domain-in", title: "Transfer a domain to NELSIS", summary: "Unlock, get the authorization code and start the transfer.", updated_at: "2026-11-20",
        body_md: `1. At your current registrar, **unlock** the domain and request the **authorization (EPP) code**.\n2. Make sure the registrant email is current: some registries send an approval email.\n3. Run the [transfer checker](/domains/transfer), enter the code and pay the transfer fee.\n4. The transfer usually completes within 5–7 days. Your website and email keep working as long as nameservers stay the same.` },
    ],
  },
  {
    slug: "email",
    name: "Email",
    description: "Mailboxes, mail apps and deliverability.",
    articles: [
      { slug: "set-up-email-on-phone", title: "Set up your business email on a phone", summary: "IMAP and SMTP settings for iPhone and Android mail apps.", updated_at: "2026-11-15",
        body_md: `Use these settings in your phone's mail app (the exact hostnames are in your portal under **Email → Connection settings**):\n\n| Setting | Value |\n| --- | --- |\n| Incoming (IMAP) port | 993, SSL/TLS |\n| Outgoing (SMTP) port | 465, SSL/TLS |\n| Username | Your full email address |\n| Password | Your mailbox password |\n\nIf sending fails, check that SMTP authentication is turned on.` },
      { slug: "add-spf-dkim-dmarc", title: "Add SPF, DKIM and DMARC records", summary: "Authenticate your domain so mail reaches the inbox.", updated_at: "2026-11-15",
        body_md: `Open **Email → Domain authentication** in the portal to see the exact records for your domain. If your domain uses NELSIS DNS, select **Publish records** and we add them for you. Otherwise, add each record at your DNS provider, then select **Check records**. Read the [blog guide](/blog/email-deliverability-spf-dkim-dmarc) for background.` },
    ],
  },
];

const draft = (slug, title, body) => ({
  slug, title, status: "draft", version: "0.1-draft", effective_date: null, updated_at: "2026-12-19",
  body_md: `> **Draft for legal review.** This text is a working draft prepared for Nelsis Limited's legal advisers. It is not yet in force and will be replaced by the approved version.\n\n${body}`,
});

export const pages = {
  "terms-of-service": draft("terms-of-service", "Terms of Service", `## 1. Who we are\n\nNELSIS CLOUD is a service of Nelsis Limited, a company registered in Bangladesh ("Nelsis", "we").\n\n## 2. Your account\n\nYou must give accurate information, keep your login credentials secure, and are responsible for activity under your account. You must be legally able to enter into contracts.\n\n## 3. Orders and payment\n\nServices are activated after payment is verified by the payment provider. Prices, billing cycles and renewal terms are shown at checkout. Recurring services renew automatically unless you turn off auto-renewal or cancel before the renewal date.\n\n## 4. Acceptable use\n\nYou agree to follow the [Acceptable Use Policy](/legal/acceptable-use-policy). We may suspend services that breach it.\n\n## 5. Your content and data\n\nYou keep ownership of your content. You are responsible for keeping your own backups unless a backup service is part of your plan.\n\n## 6. Suspension and termination\n\n[To be completed by counsel: notice periods, grounds, data retention after termination.]\n\n## 7. Liability\n\n[To be completed by counsel.]\n\n## 8. Governing law\n\n[To be completed by counsel.]`),
  "privacy-policy": draft("privacy-policy", "Privacy Policy", `## What we collect\n\n- Account details: name, email, phone, company and billing address\n- Billing records: invoices and payment references (card details are handled by payment providers and never stored by us)\n- Service data: logs needed to run and secure your services\n- Website analytics, only with your consent where consent is required\n\n## Why we use it\n\nTo provide and bill for services, keep accounts secure, meet legal obligations and, with consent, improve our website.\n\n## Who we share it with\n\nPayment providers, domain registries and registrars, and infrastructure providers needed to deliver your services, under appropriate agreements.\n\n## Your choices\n\nYou can access, correct or export your data and close your account from the portal or by contacting us. [Retention periods and legal bases to be completed by counsel.]`),
  "refund-policy": draft("refund-policy", "Refund Policy", `## Hosting\n\n[Money-back window to be confirmed by Nelsis Limited.]\n\n## Servers\n\n[Terms for VPS, VDS, dedicated and GPU servers to be confirmed.]\n\n## Non-refundable items\n\n- Domain registrations, renewals and transfers once submitted to the registry\n- Third-party licences and SSL certificates once issued\n- Setup fees for custom hardware\n\n## How refunds are paid\n\nApproved refunds go back to the original payment method where the provider supports it, or to your account wallet.`),
  "acceptable-use-policy": draft("acceptable-use-policy", "Acceptable Use Policy", `You may not use NELSIS CLOUD services to:\n\n- Send unsolicited bulk email or operate open relays\n- Host phishing pages, malware or content that infringes others' rights\n- Attack, scan or disrupt other networks or systems\n- Mine cryptocurrency\n- Host content that is illegal in Bangladesh or in the country where the server is located\n\nWe investigate abuse reports and may suspend services to protect our network and other customers. Report abuse through the [contact page](/contact) with the topic "Abuse".`),
  sla: draft("sla", "Service Level Agreement", `## Scope\n\nThis SLA will define availability commitments, how availability is measured, and the service credits available when commitments are missed.\n\n## Availability commitment\n\n[Uptime percentage per service to be set by Nelsis Limited. The website does not show an uptime figure until this SLA is approved.]\n\n## Exclusions\n\nScheduled maintenance announced in advance, issues caused by customer configuration, and events outside our reasonable control.\n\n## Service credits\n\n[Credit table to be completed.]\n\n## How to claim\n\nOpen a support ticket within [period] of the incident with the affected service and time window.`),
};
