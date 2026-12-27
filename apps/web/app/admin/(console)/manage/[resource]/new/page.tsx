import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { PageHeader } from "@/components/auth/PageHeader";
import { Unavailable } from "@/components/portal/Bits";
import { ResourceForm } from "@/components/mgmt/ResourceForm";
import { backend } from "@/lib/auth/backend";
import { requireStaff } from "@/lib/auth/session";
import type { ResourceSchema } from "@/lib/mgmt/types";

export const metadata: Metadata = { title: "New record" };
export const dynamic = "force-dynamic";

export default async function NewRecord({ params }: { params: Promise<{ resource: string }> }) {
  const { resource } = await params;
  if (!/^[a-z-]{3,30}$/.test(resource)) notFound();
  await requireStaff();
  const res = await backend<{ rows: unknown[]; schema: ResourceSchema }>(`/staff/mgmt/resources/${resource}?per_page=1`, { auth: "staff" });
  if (!res.ok) return res.problem.status === 404 ? notFound() : <Unavailable detail={res.problem.detail} />;
  const { schema } = res.data;
  if (!schema.can_create) return <Unavailable detail="You cannot create records of this type." />;
  return (
    <>
      <PageHeader title={`New: ${schema.label}`} action={<Link href={`/admin/manage/${resource}`} className="type-label text-ink-muted hover:text-ink">Back to list</Link>} />
      <div className="max-w-3xl rounded-xl border border-line bg-surface p-5 sm:p-6"><ResourceForm resource={resource} fields={schema.fields} /></div>
    </>
  );
}
