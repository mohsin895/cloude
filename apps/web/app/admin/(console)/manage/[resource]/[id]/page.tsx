import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ResourceForm } from "@/components/mgmt/ResourceForm";
import { Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { ResourceSchema } from "@/lib/mgmt/types";

export const metadata: Metadata = { title: "Record" };
export const dynamic = "force-dynamic";

export default async function Record({ params }: { params: Promise<{ resource: string; id: string }> }) {
  const { resource, id } = await params;
  if (!/^[a-z-]{3,30}$/.test(resource) || !/^[0-9a-z]{26}$/.test(id)) notFound();
  await requireStaff();
  const res = await backend<{ row: Record<string, unknown>; schema: ResourceSchema }>(`/staff/mgmt/resources/${resource}/${id}`, { auth: "staff" });
  if (!res.ok) return res.problem.status === 404 ? notFound() : <Unavailable detail={res.problem.detail} />;
  const { row, schema } = res.data;
  const dateish = (v: unknown) => (typeof v === "string" && /^\d{4}-\d{2}-\d{2}T/.test(v) ? formatDateTime(v) : v === null || v === undefined || v === "" ? "—" : String(v));
  return (
    <>
      <PageHeader title={schema.label} description={`Record ${id}`} action={<Link href={`/admin/manage/${resource}`} className="type-label text-ink-muted hover:text-ink">Back to list</Link>} />
      {schema.can_edit ? (
        <Section title="Details"><div className="max-w-3xl"><ResourceForm resource={resource} id={id} fields={schema.fields} initial={row} canDelete={schema.can_delete} /></div></Section>
      ) : null}
      {schema.readonly.length || !schema.can_edit ? (
        <Section title={schema.can_edit ? "Recorded by the system" : "Details"} description={schema.can_edit ? undefined : "You can view this record but not change it."}>
          <dl className="type-body-sm grid gap-x-6 gap-y-2 sm:grid-cols-[12rem_1fr]">
            {(schema.can_edit ? schema.readonly : [...schema.readonly, ...schema.fields.map((f) => ({ key: f.name, label: f.label }))]).map((c) => (
              <div key={c.key} className="contents"><dt className="text-ink-muted">{c.label}</dt><dd className="break-words text-ink">{dateish(row[c.key])}</dd></div>
            ))}
          </dl>
        </Section>
      ) : null}
    </>
  );
}
