import type { Metadata } from "next";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { DomainsNav } from "@/components/admin/DomainsNav";
import { TldRow } from "@/components/admin/DomainsParts";
import { backend } from "@/lib/auth/backend";
import { requireStaff } from "@/lib/auth/session";
import type { Registrar, StaffTld } from "@/lib/domains/staff";

export const metadata: Metadata = { title: "Domain extensions" };
export const dynamic = "force-dynamic";

export default async function Tlds() {
  const me = await requireStaff("services.view");
  const [res, regs] = await Promise.all([backend<StaffTld[]>("/staff/domains/tlds", { auth: "staff" }), backend<Registrar[]>("/staff/domains/registrars", { auth: "staff" })]);
  const canEdit = me.permissions.includes("domains.manage");
  return (
    <>
      <PageHeader title="Domain extensions" description="Which registrar handles each extension, and what that registrar supports for it. Transfer lock and DNSSEC stay off until you have confirmed the registry allows them; customers only see controls that are on. “Manual” sends orders for the extension to staff instead of a registrar." />
      <DomainsNav active="/admin/domains/tlds" />
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <Section title="Extensions">
          <div className="overflow-x-auto rounded-lg border border-line bg-surface">
            <table className="type-body-sm w-full border-collapse">
              <caption className="sr-only">Extensions</caption>
              <thead className="bg-surface-sunken"><tr>{["Extension", "Registrar", "", "", "", "", ""].map((h, i) => <th key={i} scope="col" className="type-overline border-b border-line px-4 py-3 text-left text-ink-muted">{h}</th>)}</tr></thead>
              <tbody className="divide-y divide-line [&_td]:px-4 [&_td]:py-3 [&_td]:align-middle">
                {res.data.map((t) => <TldRow key={`${t.id}:${t.registrar_account_id}:${t.manual}:${t.lock_supported}:${t.dnssec_supported}:${t.requires_extended_attributes}`} tld={t} registrars={regs.ok ? regs.data : []} canEdit={canEdit} />)}
              </tbody>
            </table>
          </div>
        </Section>
      )}
    </>
  );
}
