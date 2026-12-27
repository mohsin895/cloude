import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm } from "@/components/admin/EntityForm";
import { EmailNav } from "@/components/admin/EmailNav";
import { Pager, Status, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { Pagination } from "@/lib/portal/types";
import type { Suppression, TxEvent, TxMessage } from "@/lib/email/staff";

export const metadata: Metadata = { title: "Email delivery" };
export const dynamic = "force-dynamic";

export default async function Delivery({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  const me = await requireStaff("services.view");
  const q = await searchParams;
  const mq = new URLSearchParams(Object.entries({ page: q.page, status: q.status, search: q.search }).filter((e): e is [string, string] => Boolean(e[1])));
  const [msgs, events, sup] = await Promise.all([
    backend<TxMessage[]>(`/staff/email/messages?${mq}`, { auth: "staff" }),
    backend<TxEvent[]>("/staff/email/events?per_page=15", { auth: "staff" }),
    backend<Suppression[]>("/staff/email/suppressions?per_page=15", { auth: "staff" }),
  ]);
  const manage = me.permissions.includes("providers.manage");
  return (
    <>
      <PageHeader title="Email delivery" description="Platform mail sent through the transactional providers. “Accepted” means the provider took it; “delivered”, “bounced” and “complaint” come from the provider’s own events and are only monitoring hints." />
      <EmailNav active="/admin/email/delivery" />
      <p className="type-body-sm mb-4 flex flex-wrap gap-3">
        {[["", "All"], ["queued", "Queued"], ["accepted", "Accepted"], ["delivered", "Delivered"], ["bounced", "Bounced"], ["complaint", "Complaints"], ["failed", "Failed"], ["suppressed", "Suppressed"]].map(([v, l]) => (
          <Link key={v} href={v ? `/admin/email/delivery?status=${v}` : "/admin/email/delivery"} className={(q.status ?? "") === v ? "font-semibold text-ink" : "text-primary underline"}>{l}</Link>
        ))}
      </p>
      {!msgs.ok ? <p className="text-danger">{msgs.problem.detail}</p> : (
        <>
          <Table caption="Messages" head={["When", "To", "Subject", "Status"]} empty={msgs.data.length ? undefined : "No messages yet."}>
            {msgs.data.map((m) => (
              <tr key={m.id} data-testid="tx-message"><td className="whitespace-nowrap">{formatDateTime(m.created_at)}</td><td className="type-mono-sm break-all">{m.to_address}<span className="type-body-sm block text-ink-muted">{m.category} · {m.account ?? "no provider"}</span></td>
                <td>{m.subject}</td><td><Status value={m.status} />{m.detail ? <span className="type-body-sm block text-ink-muted">{m.detail}</span> : null}</td></tr>
            ))}
          </Table>
          <Pager base="/admin/email/delivery" current={q} pagination={msgs.meta.pagination as Pagination | undefined} />
        </>
      )}
      <div className="grid gap-x-6 lg:grid-cols-2">
        <Section title="Provider events" description="Most recent delivery, bounce and complaint events.">
          {events.ok ? (
            <Table caption="Events" head={["When", "Event", "Recipient"]} empty="No events yet.">
              {events.data.map((e) => <tr key={e.id}><td className="whitespace-nowrap">{formatDateTime(e.occurred_at ?? e.created_at)}</td><td>{e.event}{e.hard ? <span className="type-body-sm block text-warning">hard</span> : null}<span className="type-body-sm block text-ink-muted">{e.account}</span></td><td className="type-mono-sm break-all">{e.recipient ?? "—"}</td></tr>)}
            </Table>
          ) : <p className="text-danger">{events.problem.detail}</p>}
        </Section>
        <Section title="Suppression list" description="Addresses we will not send to again: hard bounces, spam complaints and manual entries. Removing one lets mail go to it again.">
          {sup.ok ? (
            <Table caption="Suppressions" head={["Address", "Added", ""]} empty="Nobody is suppressed.">
              {sup.data.map((s) => <tr key={s.id}><td className="type-mono-sm break-all">{s.address}<span className="type-body-sm block text-ink-muted">{s.reason}{s.detail ? ` · ${s.detail}` : ""}</span></td><td className="whitespace-nowrap">{formatDateTime(s.created_at)}</td>
                <td>{manage ? <ActionButton area="email" path={`suppressions/${s.id}`} method="DELETE" label="Remove" confirm={`Allow mail to ${s.address} again?`} /> : null}</td></tr>)}
            </Table>
          ) : <p className="text-danger">{sup.problem.detail}</p>}
          {manage ? <div className="mt-4"><EntityForm area="email" path="suppressions" method="POST" submitLabel="Suppress address" resetOnSave fields={[{ name: "address", label: "Address", type: "text", required: true, width: "half" }, { name: "note", label: "Note", type: "text", width: "half" }]} /></div> : null}
        </Section>
      </div>
    </>
  );
}
