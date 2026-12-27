"use client";
import { useRouter } from "next/navigation";
import { EntityForm, type FieldDef } from "@/components/admin/EntityForm";

const LINE_FIELDS: FieldDef[] = [
  { name: "description", label: "Description", type: "text", required: true, width: "full" },
  { name: "quantity", label: "Quantity", type: "number", required: true, width: "third" },
  { name: "unit_amount", label: "Unit price", type: "money", required: true, width: "third" },
  { name: "discount_percent", label: "Discount %", type: "number", width: "third" },
];

/* Quotation builder. Totals are computed by the server in decimal arithmetic and shown after saving. */
export function QuotationForm({ id, initial, org }: { id?: string; initial?: Record<string, unknown>; org?: string }) {
  const router = useRouter();
  const fields: FieldDef[] = [
    ...(id ? [] : ([
      { name: "organization_id", label: "Customer (organisation ID)", type: "text", required: true, width: "half", hint: "Copy it from the customer’s page address." },
      { name: "currency", label: "Currency", type: "select", required: true, options: [{ value: "BDT", label: "BDT" }, { value: "USD", label: "USD" }], width: "half" },
    ] as FieldDef[])),
    { name: "title", label: "Title", type: "text", required: true, width: "full" },
    { name: "valid_until", label: "Valid until", type: "date", width: "half", hint: "After this date the customer can no longer accept." },
    { name: "terms", label: "Terms shown to the customer", type: "textarea", width: "full" },
    { name: "internal_notes", label: "Internal notes (never shown to the customer)", type: "textarea", width: "full" },
    { name: "lines", label: "Lines", type: "rows", fields: LINE_FIELDS, addLabel: "Add line" },
  ];
  return (
    <EntityForm
      area="mgmt" fields={fields} method={id ? "PUT" : "POST"} path={id ? `quotations/${id}` : "quotations"} submitLabel={id ? "Save draft" : "Create draft"}
      initial={id ? initial : { organization_id: org ?? "", currency: "BDT", lines: [{ description: "", quantity: 1, unit_amount: "", discount_percent: 0 }] }}
      onSaved={(data) => { if (!id && typeof data.id === "string") router.push(`/admin/quotations/${data.id}`); }}
    />
  );
}
