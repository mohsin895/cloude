import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader } from "@/components/auth/PageHeader";
import { QuotationForm } from "@/components/mgmt/QuotationForm";
import { requireStaff } from "@/lib/auth/session";

export const metadata: Metadata = { title: "New quotation" };

export default async function NewQuotation({ searchParams }: { searchParams: Promise<{ org?: string }> }) {
  await requireStaff("quotes.manage");
  const { org } = await searchParams;
  return (
    <>
      <PageHeader title="New quotation" description="Saved as a draft first. Nothing reaches the customer until you submit it." action={<Link href="/admin/quotations" className="type-label text-ink-muted hover:text-ink">Back to quotations</Link>} />
      <div className="max-w-3xl rounded-xl border border-line bg-surface p-5 sm:p-6"><QuotationForm org={/^[0-9a-z]{26}$/.test(org ?? "") ? org : undefined} /></div>
    </>
  );
}
