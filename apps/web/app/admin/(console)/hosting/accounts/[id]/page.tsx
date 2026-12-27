import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm } from "@/components/admin/EntityForm";
import { HostingNav } from "@/components/admin/HostingNav";
import { Back, KeyValues, Status, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { PANEL_LABEL, type HostingAccount, type HostingOperation } from "@/lib/hosting/types";
import type { AdminServer } from "../../page";

export const metadata: Metadata = { title: "Hosting account" };
export const dynamic = "force-dynamic";

type Detail = HostingAccount & {
  organization: { id: string; name: string } | null; contact_email: string | null; operations: HostingOperation[];
  jobs: { id: string; action: string; status: string; error: string | null; created_at: string }[];
  migrations: { id: string; status: string; to_server_id: string; steps: { key: string; label: string; status: string; at: string | null; note: string | null }[] }[];
};

export default async function AccountPage({ params }: { params: Promise<{ id: string }> }) {
  const me = await requireStaff("services.view");
  const { id } = await params;
  const [res, servers] = await Promise.all([backend<Detail>(`/staff/hosting/accounts/${encodeURIComponent(id)}`, { auth: "staff" }), backend<AdminServer[]>("/staff/hosting/servers", { auth: "staff" })]);
  if (!res.ok) { if (res.status === 404) notFound(); return <p className="text-danger">{res.problem.detail}</p>; }
  const a = res.data;
  const act = me.permissions.includes("services.manage");
  const hostingManage = me.permissions.includes("hosting.manage");
  const reason = [{ name: "reason", label: "Reason (recorded)", type: "text" as const, required: true, width: "full" as const }];
  const openMigration = a.migrations.find((m) => !["completed", "failed", "cancelled"].includes(m.status));
  const targets = (servers.ok ? servers.data : []).filter((s) => s.panel === a.panel && s.id !== a.server?.id && s.status === "active");
  return (
    <>
      <Back href="/admin/hosting/accounts" label="Accounts" />
      <PageHeader title={a.primary_domain} description={<span className="inline-flex items-center gap-2"><Status value={a.status} /><span className="type-mono-sm">{a.username}</span>{a.panel ? <span>· {PANEL_LABEL[a.panel]}</span> : null}</span>} />
      <HostingNav active="/admin/hosting/accounts" />
      {a.status_message ? <p className="type-body-sm mb-4 text-danger">{a.status_message}</p> : null}
      <div className="grid gap-6 lg:grid-cols-3">
        <div className="lg:col-span-2">
          <Section title="Account">
            <KeyValues items={[
              ["Customer", a.organization?.name ?? "—"], ["Server", a.server ? `${a.server.name} (${a.server.hostname})` : "—"], ["Package", a.package ?? "—"],
              ["Contact email", a.contact_email ?? "—"], ["Confirmed by the panel", a.panel_confirmed_at ? formatDateTime(a.panel_confirmed_at) : "Not yet"],
              ["Usage", a.usage ? `Disk ${a.usage.disk_mb ?? "—"} MB · bandwidth ${a.usage.bandwidth_mb ?? "—"} MB` : "—"],
              ["Service", a.service_id ? <span key="s" className="type-mono-sm">{a.service_id}</span> : "Reseller client account"],
            ]} />
          </Section>
          <Section title="Operations" description="Every change sent to the panel, with attempts and errors.">
            <Table caption="Operations" head={["When", "Change", "Status", "Attempts", ""]} empty={a.operations.length ? undefined : "None."}>
              {a.operations.map((o) => (
                <tr key={o.id}><td className="whitespace-nowrap">{formatDateTime(o.created_at)}</td><td><Link href={`/admin/hosting/operations/${o.id}`} className="text-primary underline">{o.label}</Link>{o.summary ? <span className="type-body-sm block text-ink-muted">{o.summary}</span> : null}</td>
                  <td><Status value={o.status} />{o.error ? <span className="type-body-sm block text-danger">{o.error}</span> : null}</td><td className="tabular-nums">{o.attempts}/{o.max_attempts}</td>
                  <td>{act && ["failed", "dead"].includes(o.status) ? <ActionButton area="hosting" path={`operations/${o.id}/retry`} label="Retry" variant="secondary" /> : null}</td></tr>
              ))}
            </Table>
          </Section>
          {a.jobs.length ? (
            <Section title="Provisioning jobs" description="Jobs from orders and billing; automated ones are completed by the operations above.">
              <ul className="type-body-sm flex flex-col gap-1">{a.jobs.map((j) => <li key={j.id}>{formatDateTime(j.created_at)} · {j.action} · <Status value={j.status} />{j.error ? <span className="text-danger"> — {j.error}</span> : null}</li>)}</ul>
            </Section>
          ) : null}
          {openMigration ? (
            <Section title="Move in progress">
              <ol className="flex flex-col gap-3">{openMigration.steps.map((st) => (
                <li key={st.key} className="rounded-lg border border-line p-3">
                  <p className="type-label text-ink">{st.label} · <Status value={st.status} /></p>{st.note ? <p className="type-body-sm text-ink-muted">{st.note}</p> : null}
                  {hostingManage && st.status === "pending" && st.key !== "create_target" ? (
                    <div className="mt-2"><EntityForm area="hosting" path={`migrations/${openMigration.id}/${st.key}`} method="POST" submitLabel="Confirm this step" fields={[
                      { name: "note", label: "What was done", type: "text", required: true, width: "full" }, { name: "confirm", label: "I have checked this step is complete", type: "checkbox", width: "full" }]} /></div>
                  ) : null}
                </li>
              ))}</ol>
            </Section>
          ) : null}
        </div>
        {act && a.managed ? (
          <div>
            <Section title="Refresh"><ActionButton area="hosting" path={`accounts/${a.id}/sync`} label="Read status and usage from the panel" variant="secondary" /></Section>
            {a.status === "active" ? <Section title="Suspend"><EntityForm area="hosting" path={`accounts/${a.id}/suspend`} method="POST" submitLabel="Suspend at the panel" fields={reason} /></Section> : null}
            {a.status === "suspended" ? <Section title="Reactivate"><EntityForm area="hosting" path={`accounts/${a.id}/unsuspend`} method="POST" submitLabel="Reactivate at the panel" fields={reason} /></Section> : null}
            {["active", "suspended"].includes(a.status) ? (
              <>
                <Section title="Change package"><EntityForm area="hosting" path={`accounts/${a.id}/change_package`} method="POST" submitLabel="Change" initial={{ package: a.package ?? "" }} fields={[{ name: "package", label: "Panel package", type: "text", required: true, width: "full" }]} /></Section>
                <Section title="Terminate" description="Deletes the account and its data at the panel. Billing never does this on its own.">
                  <EntityForm area="hosting" path={`accounts/${a.id}/terminate`} method="POST" submitLabel="Terminate at the panel" fields={[
                    ...reason, { name: "username", label: `Type the username (${a.username})`, type: "text", required: true, width: "full" },
                    { name: "confirm", label: "Delete the account and all its data", type: "checkbox", width: "full" }]} />
                </Section>
                {hostingManage && !openMigration && targets.length ? (
                  <Section title="Move to another server"><EntityForm area="hosting" path={`accounts/${a.id}/migrate`} method="POST" submitLabel="Start move" fields={[
                    { name: "to_server_id", label: "Target server", type: "select", options: targets.map((t) => ({ value: t.id, label: t.name })), required: true, width: "full" }]} /></Section>
                ) : null}
              </>
            ) : null}
          </div>
        ) : null}
      </div>
    </>
  );
}
