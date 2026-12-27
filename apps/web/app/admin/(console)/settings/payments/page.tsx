import type { Metadata } from "next";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { EntityForm, type FieldDef } from "@/components/admin/EntityForm";
import { GatewayControls } from "@/components/admin/PaymentParts";
import { backend } from "@/lib/auth/backend";
import { requireStaff } from "@/lib/auth/session";
import type { StaffGateway } from "@/lib/payments/staff";

export const metadata: Metadata = { title: "Payment methods" };
export const dynamic = "force-dynamic";

const NOTES: Record<string, string> = {
  sandbox: "Development only. Not available in production.",
  bank_transfer: "Customers send a transfer and report it; your team confirms it arrived.",
  wallet: "Pays from credit already on the customer’s account.",
  sslcommerz: "Built to SSLCommerz’s v4 API. Refunds go through its refund API.",
  aamarpay: "Built to aamarPay’s JSON API. aamarPay documents no refund API, so refunds are made by your team.",
  shurjopay: "Built to shurjoPay’s token API. It sends no webhook, so payments are confirmed when the customer returns and by the scheduled check. Refunds are made by your team.",
  stripe: "Stripe Checkout (hosted). Your Stripe account’s country must be one Stripe supports for merchants.",
  paypal: "PayPal Checkout (hosted). Check your PayPal business account can receive the currencies you enable.",
};

export default async function PaymentMethodsPage() {
  await requireStaff("system.settings");
  const res = await backend<StaffGateway[]>("/staff/payment-gateways", { auth: "staff" });
  if (!res.ok) return <p className="text-danger">{res.problem.detail}</p>;
  return (
    <>
      <PageHeader title="Payment methods" description="What customers can pay with at checkout. Every online provider starts in its sandbox. Credentials are stored encrypted and never shown again; live mode needs live credentials and a payment confirmed in the sandbox first." />
      <div className="flex flex-col gap-6">
        {res.data.map((g) => {
          const cred = (mode: "sandbox" | "live"): FieldDef[] => Object.entries(g.credential_fields[mode]).map(([key, f]) => (
            { name: `credentials.${mode}.${key}`, label: `${f.label}${f.set ? " (set — leave blank to keep)" : f.required ? "" : " (optional)"}`, type: "text", width: "half", placeholder: f.set ? "••••••••" : undefined } as FieldDef));
          const fields: FieldDef[] = [
            { name: "enabled", label: "Offer at checkout", type: "checkbox", width: "half" },
            ...(g.driver === "sandbox" ? [{ name: "test_mode", label: "Test mode", type: "checkbox", width: "half" } as FieldDef] : []),
            { name: "name", label: "Name shown to customers", type: "text", required: true, width: "half" },
            { name: "payment_window_hours", label: "Hours to pay before an order is cancelled", type: "number", required: true, width: "half" },
            { name: "description", label: "Description", type: "text" },
            { name: "currencies", label: "Currencies", type: "checkboxes", options: g.supported_currencies.map((c) => ({ value: c, label: c })), hint: g.online ? "Only currencies this provider can settle are listed." : undefined },
            ...(g.driver === "bank_transfer" ? [{ name: "instructions", label: "Bank details shown to customers", type: "textarea", hint: "Bank, account name and number, branch, routing number. The payment reference is added automatically." } as FieldDef] : []),
            ...(g.online ? [...cred("sandbox"), ...cred("live")] : []),
          ];
          return (
            <Section key={g.code} title={g.name} description={NOTES[g.driver]}
              action={<span className="flex gap-2">{g.enabled ? <Badge tone="success" dot>On</Badge> : <Badge tone="neutral">Off</Badge>}{g.ready ? null : <Badge tone="warning">Needs setup</Badge>}{g.online ? (g.test_mode ? <Badge tone="warning">Sandbox</Badge> : <Badge tone="danger">Live</Badge>) : null}</span>}>
              {g.online ? <p className="type-body-sm mb-3 text-ink-muted">Sandbox credentials are used while this method is in sandbox mode, live credentials once it is live. Refunds: {g.refunds_by_api ? "sent through the provider’s API after a second person approves them." : "recorded by your team after sending them from the provider’s dashboard."}</p> : null}
              <EntityForm area="payment-gateways" path={g.code} method="PATCH" fields={fields}
                initial={{ enabled: g.enabled, test_mode: g.test_mode, name: g.name, payment_window_hours: g.payment_window_hours, description: g.description ?? "", currencies: g.currencies, instructions: g.instructions ?? "" }} />
              {g.online ? <GatewayControls gateway={g} /> : null}
            </Section>
          );
        })}
      </div>
    </>
  );
}
