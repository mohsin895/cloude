"use client";
import { useRouter } from "next/navigation";
import { EntityForm, type FieldDef } from "@/components/admin/EntityForm";

/* The create/edit form of a generic record screen. Fields come from the API's schema, so validation rules
   live in one place (the server); this only sends the values and shows its field errors. */
export function ResourceForm({ resource, id, fields, initial, canDelete }: { resource: string; id?: string; fields: FieldDef[]; initial?: Record<string, unknown>; canDelete?: boolean }) {
  const router = useRouter();
  return (
    <EntityForm
      area="mgmt" fields={fields} initial={initial} method={id ? "PUT" : "POST"} path={id ? `resources/${resource}/${id}` : `resources/${resource}`}
      submitLabel={id ? "Save changes" : "Create"}
      onSaved={() => { if (!id) router.push(`/admin/manage/${resource}`); }}
      danger={id && canDelete ? { label: "Delete", path: `resources/${resource}/${id}`, confirm: "Delete this record? This cannot be undone (the deletion is recorded in the audit history)." } : undefined}
    />
  );
}
