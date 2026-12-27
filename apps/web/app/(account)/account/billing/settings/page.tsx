import type { Metadata } from "next";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { BillingSettingsForm } from "@/components/billing/PortalBilling";
import { Denied, Unavailable } from "@/components/portal/Bits";
import { getActiveOrg, portal } from "@/lib/portal/org";

export const metadata: Metadata = { title: "Billing settings" };
export const dynamic = "force-dynamic";

export default async function BillingSettingsPage() {
  const active = await getActiveOrg();
  if (!active) return null;
  if (!active.can("billing.view")) return <><PageHeader title="Billing settings" /><Denied what="billing settings" /></>;
  const res = await portal<{ auto_pay_from_wallet: boolean; billing_email: string | null }>(active.org.id, "billing/settings");
  if (!res.ok) return <><PageHeader title="Billing settings" /><Unavailable detail={res.problem.detail} /></>;
  return (
    <>
      <PageHeader title="Billing settings" description="How invoices reach you and how renewals are paid." />
      <Section title="Payments and invoices"><BillingSettingsForm autoPay={res.data.auto_pay_from_wallet} email={res.data.billing_email} canManage={active.can("billing.manage")} /></Section>
    </>
  );
}
