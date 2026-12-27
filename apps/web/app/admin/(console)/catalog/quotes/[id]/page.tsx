import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm, type FieldDef } from "@/components/admin/EntityForm";
import { Back, KeyValues } from "@/components/portal/Bits";
import { staffCatalog } from "@/lib/admin/catalog";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { CURRENCIES } from "../../fields";

export const metadata: Metadata = { title: "Quote request" };

type Detail = Record<string, unknown> & { id: string; number: string; status: string; contact_name: string; contact_email: string; company: string | null; phone: string | null; requirements: string; currency: string;
  configuration: Record<string, unknown> | null; product: { name: string } | null; plan: { name: string } | null; organization: { id: string; name: string } | null; created_at: string; quoted_at: string | null; valid_until: string | null };

export default async function QuoteRequestPage({ params }: { params: Promise<{ id: string }> }) {
  await requireStaff("quotes.manage");
  const { id } = await params;
  const [res, cycles] = await Promise.all([staffCatalog<Detail>(`quote-requests/${id}`), staffCatalog<{ code: string; label: string }[]>("cycles")]);
  if (!res.ok) { if (res.status === 404) notFound(); return <p>{res.problem.detail}</p>; }
  const q = res.data;
  const closed = ["accepted", "withdrawn", "declined"].includes(q.status);
  const fields: FieldDef[] = [
    { name: "currency", label: "Currency", type: "select", required: true, options: CURRENCIES },
    { name: "quoted_recurring", label: "Recurring price", type: "money", required: true },
    { name: "quoted_cycle", label: "Billing period", type: "select", required: true, options: (cycles.ok ? cycles.data : []).map((c) => ({ value: c.code, label: c.label })) },
    { name: "quoted_setup", label: "Setup fee", type: "money" },
    { name: "valid_until", label: "Valid until", type: "datetime", required: true },
    { name: "quoted_terms", label: "Terms and what is included", type: "textarea", required: true },
  ];
  return (
    <>
      <Back href="/admin/catalog/quotes" label="Quote requests" />
      <PageHeader title={`Quote request ${q.number}`} description={`Status: ${q.status}${q.quoted_at ? ` · quoted ${formatDateTime(q.quoted_at)}` : ""}${q.valid_until ? ` · valid until ${formatDateTime(q.valid_until)}` : ""}`} />
      <div className="grid gap-x-6 lg:grid-cols-[1fr_1fr]">
        <div>
          <Section title="Request">
            <KeyValues items={[["Contact", `${q.contact_name} <${q.contact_email}>`], ["Company", q.company], ["Phone", q.phone], ["Customer account", q.organization?.name ?? "Not signed in"],
              ["Product", q.product ? `${q.product.name}${q.plan ? ` — ${q.plan.name}` : ""}` : "Custom"], ["Received", formatDateTime(q.created_at)]]} />
            <p className="type-body-md mt-4 whitespace-pre-wrap rounded-lg bg-surface-sunken p-4 text-ink">{q.requirements}</p>
            {q.configuration ? <details className="mt-3"><summary className="type-label cursor-pointer text-ink">Configuration from the wizard</summary><pre className="type-mono-sm mt-2 overflow-auto rounded-md bg-surface-sunken p-3">{JSON.stringify(q.configuration, null, 2)}</pre></details> : null}
          </Section>
          {!closed ? (
            <div className="flex flex-wrap gap-2">
              {q.status === "new" ? <ActionButton path={`quote-requests/${q.id}`} method="PATCH" body={{ status: "reviewing" }} label="Mark as reviewing" variant="secondary" /> : null}
              <ActionButton path={`quote-requests/${q.id}`} method="PATCH" body={{ status: "declined" }} label="Decline request" confirm="Decline this request? The customer is not emailed automatically." className="text-danger" />
            </div>
          ) : null}
        </div>
        <Section title={q.status === "quoted" ? "Update the quote" : "Send a quote"} description="The contact is emailed the price, terms and expiry. Customers with an account can accept it in the portal.">
          {closed ? <p className="type-body-md text-ink-muted">This request is {q.status}.</p> : <EntityForm fields={fields} initial={{ ...q, currency: (q.currency as string) ?? "USD", quoted_cycle: (q.quoted_cycle as string) ?? "monthly" }} path={`quote-requests/${q.id}/respond`} method="POST" submitLabel="Send quote" />}
        </Section>
      </div>
    </>
  );
}
