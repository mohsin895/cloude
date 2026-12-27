import type { Metadata } from "next";
import Link from "next/link";
import { redirect } from "next/navigation";
import { buttonVariants } from "@nelsis/ui";
import { requireCustomer } from "@/lib/auth/session";
import { getActiveOrg, portal } from "@/lib/portal/org";
import type { CheckoutOptions } from "@/lib/api/orders";
import { Section } from "@/components/site/Section";
import { ApiUnavailable } from "@/components/site/ApiUnavailable";
import { CheckoutForm } from "@/components/site/CheckoutForm";

export const dynamic = "force-dynamic";
export const metadata: Metadata = { title: "Checkout", robots: { index: false } };

export default async function CheckoutPage({ searchParams }: { searchParams: Promise<{ country?: string }> }) {
  await requireCustomer("/checkout");
  const active = await getActiveOrg();
  if (!active) {
    return (
      <Section><div className="mx-auto max-w-xl text-center">
        <h1 className="type-heading-lg mb-3 text-ink">Create an organisation to order</h1>
        <p className="type-body-md mb-6 text-ink-muted">Orders, invoices and services belong to an organisation (your company or yourself).</p>
        <Link href="/account/organizations" className={buttonVariants()}>Create an organisation</Link>
      </div></Section>
    );
  }
  if (!active.can("services.manage")) {
    return <Section><div className="mx-auto max-w-xl text-center"><h1 className="type-heading-lg mb-3 text-ink">You can’t order for {active.org.name}</h1>
      <p className="type-body-md text-ink-muted">Your role in this organisation doesn’t include ordering services. Ask an owner or administrator, or switch organisation in your account.</p></div></Section>;
  }
  const { country } = await searchParams;
  const r = await portal<CheckoutOptions>(active.org.id, "checkout", { query: { country: country ?? active.org.country_code ?? undefined } });
  if (!r.ok) return <Section><ApiUnavailable /></Section>;
  if (r.data.cart.count === 0) redirect("/cart");
  return <CheckoutForm options={r.data} orgName={active.org.name} />;
}
