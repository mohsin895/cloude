import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { Notice } from "@/components/auth/Notice";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Back, Denied, KeyValues, Status, Table, Unavailable } from "@/components/portal/Bits";
import { formatDateTime } from "@/lib/auth/format";
import { megabytes } from "@/lib/portal/format";
import { getActiveOrg, portal } from "@/lib/portal/org";
import { type ClientSettings, type DnsRecord, type DomainDetail, type MailOp, type QuarantineItem } from "@/lib/email/types";
import { ClientBlock } from "../ClientBlock";
import { CheckDnsForm, CreateMailboxForm, DeleteDomainForm, DmarcForm, MxModeForm, PublishDnsForm, RestoreMxForm, SpamForm } from "../EmailForms";

export const metadata: Metadata = { title: "Email domain" };
export const dynamic = "force-dynamic";

function Records({ records, observed }: { records: DnsRecord[]; observed: DomainDetail["dns"]["observed"] }) {
  return (
    <Table caption="DNS records to publish" head={["Purpose", "Type", "Name", "Value", "Seen now"]} empty="No records needed.">
      {records.map((r) => {
        const o = observed[r.key];
        return (
          <tr key={`${r.key}-${r.name}-${r.content}`} data-testid="dns-record">
            <td><span className="type-label">{r.purpose}</span><span className="type-body-sm block max-w-xs text-ink-muted">{r.why}</span>{r.required ? null : <span className="type-body-sm block text-ink-muted">Recommended</span>}</td>
            <td className="type-mono-sm">{r.type}{r.priority !== null ? ` · ${r.priority}` : ""}</td>
            <td className="type-mono-sm break-all">{r.name}</td>
            <td className="type-mono-sm max-w-md break-all">{r.content}</td>
            <td>{o ? <><Status value={o.status} />{o.detail ? <span className="type-body-sm block max-w-xs text-ink-muted">{o.detail}</span> : null}</> : <span className="type-body-sm text-ink-muted">Not checked</span>}</td>
          </tr>
        );
      })}
    </Table>
  );
}

export default async function EmailDomainPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params;
  const active = await getActiveOrg();
  if (!active) notFound();
  if (!active.can("services.view")) return <Denied what="email" />;
  const [res, ops, quarantine] = await Promise.all([
    portal<DomainDetail>(active.org.id, `email/domains/${id}`),
    portal<MailOp[]>(active.org.id, `email/domains/${id}/operations`),
    portal<QuarantineItem[]>(active.org.id, `email/domains/${id}/quarantine`),
  ]);
  if (!res.ok) { if (res.status === 404) notFound(); return <Unavailable detail={res.problem.detail} />; }
  const d = res.data;
  const can = d.can_manage;
  const verified = d.verification.status === "verified";
  const pkg = d.entitlements.package;
  const checkedAt = d.dns.checked_at ? formatDateTime(d.dns.checked_at) : "never";
  const mxMissing = d.dns_status.mx !== "ok";
  const ownership = d.dns.records.filter((r) => r.key === "ownership");
  const rest = d.dns.records.filter((r) => r.key !== "ownership");
  const qAvailable = quarantine.ok && Boolean((quarantine.meta as { available?: boolean } | undefined)?.available);

  return (
    <>
      <Back href="/account/email" label="Business email" />
      <PageHeader title={d.domain} description={<span className="inline-flex flex-wrap items-center gap-2"><Status value={verified ? d.status : "needs_verification"} />{d.pending ? <span>{d.pending} change{d.pending === 1 ? "" : "s"} in progress</span> : null}</span>} />
      {d.platform.error ? <Notice tone="warning" className="mb-6">The mail platform reported a problem with this domain: {d.platform.error}. Our team has been alerted. Your existing mail is not affected unless a message below says so.</Notice> : null}
      {!d.platform.managed && verified ? <Notice tone="info" className="mb-6">Mailboxes for this domain are set up by our team. Open a support ticket to add or change them.</Notice> : null}

      <Section title="Setup" description={`DNS last checked: ${checkedAt}. A step turns to “Done” only when the internet really shows the record.`}>
        <ol className="flex flex-col gap-4" data-testid="setup-steps">
          {d.steps.map((s, i) => (
            <li key={s.key} className="rounded-xl border border-line bg-surface p-4" data-step={s.key} data-state={s.status}>
              <div className="flex flex-wrap items-center justify-between gap-2"><h3 className="type-heading-sm text-ink">{i + 1}. {s.title}</h3><Status value={s.status} /></div>
              {s.help ? <p className="type-body-md mt-2 text-ink-muted">{s.help}</p> : null}
              {s.status !== "done" && s.records.length ? <div className="mt-3"><Records records={s.records} observed={d.dns.observed} /></div> : null}
            </li>
          ))}
        </ol>
        {can ? (
          <div className="mt-6 grid gap-6 md:grid-cols-2">
            <div><h3 className="type-label mb-2 text-ink">Check what the internet sees</h3><CheckDnsForm domainId={d.id} /><p className="type-body-sm mt-2 text-ink-muted">DNS changes can take minutes to appear. Checks are limited to a few per minute.</p></div>
            {d.dns.hosted_by_us ? (
              <div>
                <h3 className="type-label mb-2 text-ink">Your DNS is hosted with NELSIS</h3>
                <PublishDnsForm domainId={d.id} includeMx={verified && d.mx_mode === "hosted"} />
                {d.dns.previous_mx_saved ? <div className="mt-4"><RestoreMxForm domainId={d.id} /></div> : null}
              </div>
            ) : <p className="type-body-md text-ink-muted">Your DNS is hosted elsewhere, so add the records above at your DNS provider and press “Check now”. We never change DNS we do not host.</p>}
          </div>
        ) : null}
      </Section>

      {verified && ownership.length === 0 && rest.length ? (
        <Section title="All DNS records" description="Everything your domain needs for mail to arrive and to be trusted by other servers."><Records records={rest} observed={d.dns.observed} /></Section>
      ) : null}
      {mxMissing && verified ? <Notice tone="info" className="mb-6">Incoming mail will not reach these mailboxes until the MX records point to us. Until then, mail still goes to your current provider.</Notice> : null}

      {verified ? (
        <Section title={`Mailboxes on ${d.domain}`} description={pkg ? `${d.entitlements.usage.mailboxes} of ${pkg.mailboxes} mailboxes · ${megabytes(d.entitlements.usage.allocated_mb)} of ${megabytes(pkg.storage_pool_mb)} storage handed out` : undefined}>
          <Table caption="Mailboxes" head={["Address", "Storage", "Status", ""]} empty="No mailboxes yet.">
            {d.mailboxes_list.map((b) => (
              <tr key={b.id} data-testid="mailbox-row">
                <td className="type-mono-sm">{b.address}{b.name ? <span className="type-body-sm block text-ink-muted">{b.name}</span> : null}</td>
                <td>{b.used_mb !== null ? `${megabytes(b.used_mb)} of ${megabytes(b.quota_mb)}` : `${megabytes(b.quota_mb)} · usage not reported yet`}{b.used_percent !== null && b.used_percent >= 85 ? <span className="type-body-sm block text-warning">{b.used_percent}% full</span> : null}</td>
                <td><Status value={b.status} />{b.pending.length ? <span className="type-body-sm block text-ink-muted">change in progress</span> : null}{b.error ? <span className="type-body-sm block text-danger">{b.error}</span> : null}</td>
                <td><Link href={`/account/email/mailbox/${b.id}`} className="text-primary underline">Manage</Link></td>
              </tr>
            ))}
          </Table>
          {can && d.platform.managed && pkg ? (
            <div className="mt-6 max-w-2xl"><h3 className="type-heading-sm mb-3 text-ink">New mailbox</h3>
              {d.entitlements.usage.mailboxes >= pkg.mailboxes ? <Notice tone="warning">Your plan’s mailbox limit is reached.</Notice> : <CreateMailboxForm domainId={d.id} domain={d.domain} defaultQuota={pkg.default_quota_mb} maxQuota={pkg.max_quota_mb} />}
            </div>
          ) : null}
        </Section>
      ) : null}

      {verified && d.client ? <ClientBlock c={d.client} title="Email client settings" /> : null}

      {verified && can ? (
        <div className="grid gap-x-6 lg:grid-cols-2">
          <Section title="Incoming mail"><MxModeForm domainId={d.id} mode={d.mx_mode} /></Section>
          <Section title="DMARC"><DmarcForm domainId={d.id} policy={d.dmarc.policy} report={d.dmarc.report_address} /></Section>
          <Section title="Spam and phishing protection"><SpamForm domainId={d.id} level={d.spam.spam_level} phishing={d.spam.phishing_protection} allow={d.spam.allow_senders} block={d.spam.block_senders} /></Section>
          <Section title="Held mail" description="Messages the filter held back, newest first.">
            {quarantine.ok && qAvailable ? (
              <Table caption="Quarantine" head={["From", "Subject", "Score"]} empty="Nothing held.">
                {quarantine.data.map((q) => <tr key={q.id}><td className="type-mono-sm break-all">{q.from}</td><td>{q.subject}</td><td>{q.score}</td></tr>)}
              </Table>
            ) : <p className="type-body-md text-ink-muted">The held-mail list is not available for this domain right now.</p>}
          </Section>
        </div>
      ) : null}

      <Section title="Recent changes" description="What was asked of the mail platform, and what happened.">
        <Table caption="Email operations" head={["When", "Change", "Status"]} empty="No changes yet.">
          {(ops.ok ? ops.data : []).filter((o) => !o.action.endsWith("_sync")).map((o) => (
            <tr key={o.id}><td className="whitespace-nowrap">{formatDateTime(o.created_at)}</td><td>{o.label}{o.subject ? <span className="type-body-sm block text-ink-muted">{o.subject}</span> : null}</td><td><Status value={o.status} />{o.message ? <span className="type-body-sm block text-ink-muted">{o.message}</span> : null}</td></tr>
          ))}
        </Table>
      </Section>

      {can ? <Section title="Remove this domain"><DeleteDomainForm domainId={d.id} domain={d.domain} /></Section> : null}
    </>
  );
}
