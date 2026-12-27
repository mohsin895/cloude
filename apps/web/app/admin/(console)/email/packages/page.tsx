import type { Metadata } from "next";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm, type FieldDef } from "@/components/admin/EntityForm";
import { EmailNav } from "@/components/admin/EmailNav";
import { Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { requireStaff } from "@/lib/auth/session";
import { megabytes } from "@/lib/portal/format";
import type { StaffPackage } from "@/lib/email/staff";

export const metadata: Metadata = { title: "Email packages" };
export const dynamic = "force-dynamic";


export default async function Packages() {
  const me = await requireStaff("services.view");
  const res = await backend<StaffPackage[]>("/staff/email/packages", { auth: "staff" });
  const manage = me.permissions.includes("providers.manage");
  const fields = (): FieldDef[] => [
    { name: "name", label: "Name", type: "text", required: true, width: "third" },
    { name: "plan_id", label: "Catalog plan id", type: "text", hint: "The plan’s id from the catalog. A service on that plan gets this package; one package per plan.", width: "third" },
    { name: "active", label: "Active", type: "checkbox", width: "third" },
    { name: "mailboxes_included", label: "Mailboxes", type: "number", required: true, width: "third" },
    { name: "domains_included", label: "Domains", type: "number", width: "third" },
    { name: "send_limit_per_hour", label: "Sends per hour, per mailbox", type: "number", width: "third" },
    { name: "storage_per_mailbox_mb", label: "Default mailbox size (MB)", type: "number", required: true, width: "third" },
    { name: "max_mailbox_quota_mb", label: "Largest mailbox (MB)", type: "number", required: true, width: "third" },
    { name: "storage_pool_mb", label: "Shared storage pool (MB)", type: "number", required: true, width: "third" },
  ];
  return (
    <>
      <PageHeader title="Email packages" description="What each email plan allows. Customers cannot create more mailboxes, domains or storage than their package, and the limits are checked on the server. Prices live in the catalog, not here." />
      <EmailNav active="/admin/email/packages" />
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <Section title="Packages">
          <Table caption="Email packages" head={["Package", "Mailboxes", "Domains", "Storage", "Sending", "Services", ""]} empty={res.data.length ? undefined : "No packages yet."}>
            {res.data.map((p) => (
              <tr key={p.id} data-testid="email-package">
                <td><span className="type-label">{p.name}</span><span className="type-body-sm block text-ink-muted">{p.plan_name ?? "Not linked to a plan"}</span></td>
                <td>{p.mailboxes_included}</td><td>{p.domains_included}</td>
                <td>{megabytes(p.storage_per_mailbox_mb)} default · up to {megabytes(p.max_mailbox_quota_mb)}<span className="type-body-sm block text-ink-muted">pool {megabytes(p.storage_pool_mb)}</span></td>
                <td>{p.send_limit_per_hour}/h</td>
                <td>{p.services}</td>
                <td>{manage ? <ActionButton area="email" path={`packages/${p.id}`} method="PATCH" body={{ active: !p.active }} label={p.active ? "Deactivate" : "Activate"} confirm={p.active ? "Deactivate this package? New services on its plan will not get email." : undefined} /> : <Badge tone={p.active ? "success" : "neutral"}>{p.active ? "Active" : "Inactive"}</Badge>}</td>
              </tr>
            ))}
          </Table>
        </Section>
      )}
      {manage && res.ok ? res.data.map((p) => (
        <details key={p.id} className="mb-4 rounded-xl border border-line bg-surface p-4"><summary className="type-label cursor-pointer text-ink">Edit {p.name}</summary>
          <div className="mt-4"><EntityForm area="email" path={`packages/${p.id}`} method="PATCH" initial={p} fields={fields()} /></div></details>
      )) : null}
      {manage ? (
        <Section title="New package" description="Limits must be consistent: the largest mailbox and the storage pool can’t be smaller than the default mailbox size.">
          <EntityForm area="email" path="packages" method="POST" submitLabel="Create package" resetOnSave initial={{ active: true, domains_included: 1, send_limit_per_hour: 100 }} fields={fields()} />
        </Section>
      ) : null}
    </>
  );
}
