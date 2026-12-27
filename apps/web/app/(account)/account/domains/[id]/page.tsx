import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { Notice } from "@/components/auth/Notice";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Back, Denied, KeyValues, Status, Table, Unavailable } from "@/components/portal/Bits";
import { formatDate, formatDateTime } from "@/lib/auth/format";
import { getActiveOrg, portal } from "@/lib/portal/org";
import type { DomainContacts, DomainDetail, DomainOperation } from "@/lib/portal/types";
import { AutoRenewForm } from "./DomainForms";
import { CancelTransferForm, ContactForm, NameserversForm, RenewControl, ToggleForm, TransferOutForm } from "./DomainControls";

export const metadata: Metadata = { title: "Domain" };

export default async function DomainPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params;
  const active = await getActiveOrg();
  if (!active) notFound();
  if (!active.can("services.view")) return <Denied what="domains" />;
  const [res, ops, contacts] = await Promise.all([
    portal<DomainDetail>(active.org.id, `domains/${id}`),
    portal<DomainOperation[]>(active.org.id, `domains/${id}/operations`),
    portal<DomainContacts>(active.org.id, `domains/${id}/contacts`),
  ]);
  if (!res.ok) { if (res.status === 404) notFound(); return <Unavailable detail={res.problem.detail} />; }
  const d = res.data;
  const caps = d.capabilities;
  const managed = Boolean(caps?.managed);
  const can = d.can_manage;
  const pending = new Set(d.pending_changes ?? []);
  const live = ["active", "expiring"].includes(d.status);
  return (
    <>
      <Back href="/account/domains" label="Domain portfolio" />
      <PageHeader title={d.fqdn} description={<span className="inline-flex items-center gap-2"><Status value={d.status} />{d.days_to_expiry !== null ? (d.days_to_expiry < 0 ? `Expired ${formatDate(d.expires_at)}` : `Expires ${formatDate(d.expires_at)} (in ${d.days_to_expiry} days)`) : null}</span>} />
      {!managed ? <Notice tone="info" className="mb-6">This domain’s registry changes (transfer lock, WHOIS privacy and name servers) are made by our domains team. Open a support ticket and we’ll make the change for you.</Notice> : null}
      {d.needs_attention ? <Notice tone="warning" className="mb-6">Something about this domain needs our domains team’s attention. They have been alerted. Your domain is not affected unless it says so below.</Notice> : null}
      {d.transfer?.state ? <Notice tone="info" className="mb-6">Transfer in progress: {d.transfer.state}{d.transfer.message ? ` (${d.transfer.message})` : ""}.{caps?.transfer_cancel && can ? <CancelTransferForm domainId={d.id} /> : null}</Notice> : null}
      <div className="grid gap-x-6 lg:grid-cols-2">
        <Section title="Registration">
          <KeyValues items={[["Extension", d.tld], ["Registered", formatDate(d.registered_at)], ["Expires", formatDate(d.expires_at)], ["Transfer lock", d.locked ? "Locked" : "Unlocked"], ["WHOIS privacy", d.privacy ? "On" : "Off"], ["DNSSEC", d.dnssec ? "On" : "Off"],
            ["Last checked with registrar", d.last_synced_at ? formatDateTime(d.last_synced_at) : "Not yet"]]} />
        </Section>
        <Section title="Renewal">
          <div className="flex flex-col gap-4">
            {d.can_manage ? <AutoRenewForm domainId={d.id} on={d.auto_renew} /> : <p className="type-body-md text-ink-muted">Auto-renew is {d.auto_renew ? "on" : "off"}. Your role can’t change it.</p>}
            {can && caps?.renew && d.renewal ? <RenewControl fqdn={d.fqdn} maxYears={d.renewal.max_years} /> : null}
            <p className="type-body-sm text-ink-muted">Renewals are paid first. The new expiry date appears here after the registrar confirms it.</p>
          </div>
        </Section>
        <Section title="Name servers" action={d.dns_zone ? <Link href={`/account/dns/${d.dns_zone.id}`} className="type-label text-primary hover:underline">Manage DNS records</Link> : null}>
          {d.nameservers.length ? <ul className="type-mono-sm mb-4 flex flex-col gap-1 text-ink">{d.nameservers.map((n) => <li key={n}>{n}</li>)}</ul> : <p className="type-body-md mb-4 text-ink-muted">No name servers set.</p>}
          {can && caps?.nameservers && live ? <NameserversForm domainId={d.id} current={d.nameservers} /> : null}
          {pending.has("set_nameservers") ? <p className="type-body-sm mt-2 text-warning">A name server change is being applied at the registrar.</p> : null}
        </Section>
        <Section title="Security and privacy">
          {can && live && managed ? (
            <div className="flex flex-col gap-6">
              {caps?.lock ? <ToggleForm domainId={d.id} kind="lock" on={d.locked} title="Transfer lock" onLabel="locked" offLabel="unlocked" description="A locked domain cannot be moved to another registrar." pending={pending.has("set_lock")} /> : null}
              {caps?.privacy ? <ToggleForm domainId={d.id} kind="privacy" on={d.privacy} title="WHOIS privacy" onLabel="on" offLabel="off" description="Hides your contact details from public WHOIS lookups where the registry allows it." pending={pending.has("set_privacy")} /> : null}
              {caps?.dnssec ? <ToggleForm domainId={d.id} kind="dnssec" on={Boolean(d.dnssec)} title="DNSSEC" onLabel="on" offLabel="off" description="Signs your DNS records. Only works while the domain uses the registrar’s name servers." pending={pending.has("set_dnssec")} /> : null}
              {!caps?.lock && !caps?.privacy && !caps?.dnssec ? <p className="type-body-md text-ink-muted">These settings are not available online for this extension.</p> : null}
            </div>
          ) : <p className="type-body-md text-ink-muted">{live ? "Our domains team changes these for you." : "Available once the domain is active."}</p>}
        </Section>
        <Section title="Contacts">
          {d.contacts.length ? (
            <Table caption="Domain contacts" head={["Role", "Name", "Email", "Country"]}>
              {d.contacts.map((c) => <tr key={c.role}><td className="capitalize">{c.role}</td><td>{c.name}{c.organization ? <span className="type-body-sm block text-ink-muted">{c.organization}</span> : null}</td><td>{c.email}</td><td>{c.country_code}</td></tr>)}
            </Table>
          ) : <p className="type-body-md text-ink-muted">No contacts on file.</p>}
          {can && live && contacts.ok ? <div className="mt-4"><ContactForm domainId={d.id} data={contacts.data} /></div> : null}
        </Section>
        {can && live && caps?.transfer_out ? (
          <Section title="Transfer to another registrar"><TransferOutForm domainId={d.id} blocked={d.transfer_out_blocked ?? null} authorized={d.transfer_out_authorized_at ? formatDateTime(d.transfer_out_authorized_at) : null} /></Section>
        ) : null}
      </div>
      <Section title="Recent changes" description="What was asked of the registrar for this domain, and what happened.">
        <Table caption="Domain operations" head={["When", "Change", "Status"]} empty="No changes yet.">
          {(ops.ok ? ops.data : []).filter((o) => o.action !== "sync").map((o) => (
            <tr key={o.id}><td className="whitespace-nowrap">{formatDateTime(o.created_at)}</td><td>{o.label ?? o.action}</td><td><Status value={o.status} />{o.message ? <span className="type-body-sm block text-ink-muted">{o.message}</span> : null}</td></tr>
          ))}
        </Table>
      </Section>
    </>
  );
}
