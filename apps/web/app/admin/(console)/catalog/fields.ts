import type { FieldDef } from "@/components/admin/EntityForm";

export const CURRENCIES = [{ value: "BDT", label: "BDT" }, { value: "USD", label: "USD" }];
export const VISIBILITY = [{ value: "public", label: "Public — listed" }, { value: "unlisted", label: "Unlisted — direct link only" }, { value: "hidden", label: "Hidden — not sold" }];
export const STATUS = [{ value: "active", label: "Active" }, { value: "draft", label: "Draft" }, { value: "retired", label: "Retired" }];

export function productFields(groups: { value: string; label: string }[], sets: Record<string, string>): FieldDef[] {
  return [
    { name: "name", label: "Name", type: "text", required: true, width: "half" },
    { name: "slug", label: "URL slug", type: "text", required: true, hint: "Lowercase letters, numbers and hyphens.", width: "half" },
    { name: "summary", label: "Summary", type: "text", required: true, width: "full" },
    { name: "product_group_id", label: "Category", type: "select", options: groups, empty: "No category" },
    { name: "kind", label: "Kind", type: "select", required: true, options: ["hosting", "server", "email", "addon", "service"].map((v) => ({ value: v, label: v[0]!.toUpperCase() + v.slice(1) })) },
    { name: "attribute_set", label: "Package attributes", type: "select", required: true, options: Object.entries(sets).map(([value, label]) => ({ value, label })), hint: "Which specifications its plans describe." },
    { name: "status", label: "Status", type: "select", required: true, options: STATUS },
    { name: "visibility", label: "Visibility", type: "select", required: true, options: VISIBILITY },
    { name: "tax_class", label: "Tax class", type: "text", required: true, hint: "Matches tax rules, e.g. standard." },
    { name: "requires_location", label: "Customer chooses a location", type: "checkbox" },
    { name: "requires_domain", label: "Needs a domain", type: "checkbox" },
    { name: "quote_only", label: "Priced by quote only", type: "checkbox", hint: "Custom and enterprise products." },
    { name: "description", label: "Description", type: "textarea" },
    { name: "search_keywords", label: "Search keywords", type: "text", width: "full", hint: "Extra words customers might search for." },
    { name: "sort", label: "Order", type: "number" },
  ];
}

export const PLAN_FIELDS: FieldDef[] = [
  { name: "name", label: "Name", type: "text", required: true, width: "half" },
  { name: "slug", label: "URL slug", type: "text", required: true, width: "half" },
  { name: "tagline", label: "Tagline", type: "text", width: "full" },
  { name: "status", label: "Status", type: "select", required: true, options: STATUS },
  { name: "visibility", label: "Visibility", type: "select", required: true, options: VISIBILITY },
  { name: "availability", label: "Availability", type: "select", required: true, options: [{ value: "available", label: "Available" }, { value: "limited", label: "Limited" }, { value: "sold_out", label: "Sold out" }, { value: "quote", label: "Quote only" }] },
  { name: "featured", label: "Highlight as popular", type: "checkbox" },
  { name: "sort", label: "Order", type: "number" },
  { name: "features", label: "Feature bullets", type: "list", width: "full", hint: "Short phrases shown on plan cards, separated by commas." },
  { name: "description", label: "Description", type: "textarea" },
];

export function priceRowFields(cycles: { value: string; label: string }[], allowNoCycle = false): FieldDef[] {
  return [
    { name: "cycle", label: "Billing period", type: "select", options: cycles, required: !allowNoCycle, empty: allowNoCycle ? "One-time" : undefined, width: "third" },
    { name: "currency", label: "Currency", type: "select", options: CURRENCIES, required: true, width: "third" },
    { name: "amount", label: "Price", type: "money", required: true, width: "third" },
    { name: "setup_fee", label: "Setup fee", type: "money", width: "third" },
  ];
}
