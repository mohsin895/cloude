import type { Metadata } from "next";
import Link from "next/link";
import { EmptyState, Icon, UsageMeter } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Denied, Status, Unavailable } from "@/components/portal/Bits";
import { megabytes } from "@/lib/portal/format";
import { getActiveOrg, portal } from "@/lib/portal/org";
import type { EmailService } from "@/lib/email/types";
import { AddDomainForm } from "./EmailForms";

export const metadata: Metadata = { title: "Business email" };
export const dynamic = "force-dynamic";

export default async function EmailPage() {
  const active = await getActiveOrg();
  if (!active) return null;
  if (!active.can("services.view")) return <><PageHeader title="Business email" /><Denied what="email" /></>;
  const res = await portal<EmailService[]>(active.org.id, "email/services");
  if (!res.ok) return <><PageHeader title="Business email" /><Unavailable detail={res.problem.detail} /></>;
  const manage = active.can("services.manage") && Boolean((res.meta as { can_manage?: boolean } | undefined)?.can_manage);
  const services = res.data;

  return (
    <>
      <PageHeader title="Business email" description="Mailboxes on your own domain. Add a domain, prove you own it, publish the DNS records, then create mailboxes. Every change is confirmed by the mail platform before it shows here." />
      {services.length === 0 ? <EmptyState icon={<Icon name="email" />} title="No business email yet" description="Order a business email package to get mailboxes on your own domain." /> : services.map((s) => {
        const pkg = s.package;
        const atDomainLimit = pkg ? s.usage.domains >= pkg.domains : false;
        return (
          <section key={s.id} className="mb-10" data-testid="email-service" aria-label={s.label ?? s.package_name}>
            <div className="mb-4 flex flex-wrap items-center gap-3"><h2 className="type-heading-md text-ink">{s.label ?? s.package_name}</h2><Status value={s.status} /><span className="type-body-sm text-ink-muted">{s.package_name}</span></div>
            {pkg ? (
              <div className="mb-6 grid gap-4 md:grid-cols-3">
                <UsageMeter label="Mailboxes" used={s.usage.mailboxes} total={pkg.mailboxes} unit="" />
                <UsageMeter label="Domains" used={s.usage.domains} total={pkg.domains} unit="" />
                <UsageMeter label="Storage handed out" used={Math.round(s.usage.allocated_mb / 102.4) / 10} total={Math.round(pkg.storage_pool_mb / 102.4) / 10} unit="GB" />
              </div>
            ) : null}
            <div className="grid gap-4 md:grid-cols-2">
              {s.domains_list.map((d) => (
                <Link key={d.id} href={`/account/email/${d.id}`} data-testid="mail-domain-card" className="rounded-xl border border-line bg-surface p-5 hover:border-line-strong">
                  <div className="mb-3 flex items-center justify-between gap-2"><span className="type-heading-sm text-ink">{d.domain}</span><Status value={d.ownership === "verified" ? d.status : "needs_verification"} /></div>
                  <p className="type-body-sm text-ink-muted">{d.mailboxes} mailbox{d.mailboxes === 1 ? "" : "es"} · {megabytes(d.used_mb)} used of {megabytes(d.quota_mb)}</p>
                  <div className="type-body-sm mt-3 flex flex-wrap items-center gap-x-3 gap-y-1"><span>MX</span><Status value={d.dns_status.mx} /><span>SPF</span><Status value={d.dns_status.spf} /><span>DKIM</span><Status value={d.dns_status.dkim} /><span>DMARC</span><Status value={d.dns_status.dmarc} /></div>
                </Link>
              ))}
            </div>
            {manage && s.status === "active" ? (
              <Section title="Add a domain" description="We never create anything for a domain until a DNS check proves it is yours.">
                <div className="max-w-xl"><AddDomainForm serviceId={s.id} disabled={atDomainLimit ? "Your plan’s domain limit is reached." : undefined} /></div>
              </Section>
            ) : null}
          </section>
        );
      })}
    </>
  );
}
