import type { Metadata } from "next";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm, type FieldDef } from "@/components/admin/EntityForm";
import { Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { requireStaff } from "@/lib/auth/session";

export const metadata: Metadata = { title: "Knowledge base" };
export const dynamic = "force-dynamic";

type Kb = {
  categories: { id: string; slug: string; name: string; description: string; sort: number }[];
  articles: { id: string; kb_category_id: string; slug: string; title: string; summary: string; body_md: string; status: string; kind: string; product_scope: string | null; sort: number; views: number; helpful_yes: number; helpful_no: number }[];
  faqs: { id: string; scope: string; question: string; answer_md: string; sort: number; published: boolean }[];
};

export default async function KnowledgeAdmin() {
  await requireStaff("cms.manage");
  const r = await backend<Kb>("/staff/knowledge", { auth: "staff" });
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  const { categories, articles, faqs } = r.data;
  const catOptions = categories.map((c) => ({ value: c.id, label: c.name }));
  const articleFields: FieldDef[] = [
    { name: "title", label: "Title", type: "text", required: true, width: "half" }, { name: "slug", label: "Slug", type: "text", required: true, width: "half", hint: "Appears in the address: /knowledge-base/<slug>" },
    { name: "kb_category_id", label: "Category", type: "select", required: true, options: catOptions, width: "third" },
    { name: "kind", label: "Type", type: "select", required: true, options: [{ value: "article", label: "Guide" }, { value: "troubleshooting", label: "Troubleshooting" }], width: "third" },
    { name: "status", label: "Status", type: "select", required: true, options: [{ value: "draft", label: "Draft" }, { value: "published", label: "Published" }], width: "third" },
    { name: "product_scope", label: "Product (optional)", type: "text", width: "third", hint: "e.g. hosting, domains, email" }, { name: "sort", label: "Order", type: "number", width: "third" },
    { name: "summary", label: "Summary", type: "text", required: true, width: "full" }, { name: "body_md", label: "Body (Markdown)", type: "textarea", required: true },
  ];
  const faqFields: FieldDef[] = [
    { name: "scope", label: "Where it appears", type: "text", required: true, width: "third", hint: "general, or e.g. hosting" }, { name: "sort", label: "Order", type: "number", width: "third" }, { name: "published", label: "Published", type: "checkbox", width: "third" },
    { name: "question", label: "Question", type: "text", required: true, width: "full" }, { name: "answer_md", label: "Answer (Markdown)", type: "textarea", required: true },
  ];
  const catFields: FieldDef[] = [{ name: "name", label: "Name", type: "text", required: true, width: "third" }, { name: "slug", label: "Slug", type: "text", required: true, width: "third" }, { name: "sort", label: "Order", type: "number", width: "third" }, { name: "description", label: "Description", type: "text", required: true, width: "full" }];
  const box = (title: string, meta: string | undefined, body: React.ReactNode, key?: string) => <details key={key} className="rounded-lg border border-line bg-surface"><summary className="type-label cursor-pointer px-4 py-3 text-ink">{title}{meta ? <span className="type-body-sm ml-2 font-normal text-ink-muted">{meta}</span> : null}</summary><div className="border-t border-line p-4">{body}</div></details>;
  return (
    <>
      <PageHeader title="Knowledge base" description="Guides, troubleshooting articles and FAQs shown on the public help pages. Only published items are visible; every change is written to the audit log." />
      <Section title="Articles">
        <div className="flex flex-col gap-3">
          {articles.map((a) => box(a.title, `${a.kind} · ${a.status} · ${a.views} views · ${a.helpful_yes} helpful / ${a.helpful_no} not`, <>
            <EntityForm area="knowledge" path={`articles/${a.id}`} method="PUT" fields={articleFields} initial={a} />
            <div className="mt-3"><ActionButton area="knowledge" path={`articles/${a.id}`} method="DELETE" label="Delete article" confirm={`Delete “${a.title}”? This cannot be undone.`} /></div></>, a.id))}
          {box("Add an article", undefined, <EntityForm area="knowledge" path="articles" method="POST" fields={articleFields} initial={{ status: "draft", kind: "article", sort: 0 }} resetOnSave submitLabel="Create article" />)}
        </div>
      </Section>
      <Section title="FAQ">
        <div className="flex flex-col gap-3">
          {faqs.map((f) => box(f.question, `${f.scope}${f.published ? "" : " · draft"}`, <><EntityForm area="knowledge" path={`faqs/${f.id}`} method="PUT" fields={faqFields} initial={f} /><div className="mt-3"><ActionButton area="knowledge" path={`faqs/${f.id}`} method="DELETE" label="Delete" confirm="Delete this FAQ?" /></div></>, f.id))}
          {box("Add a question", undefined, <EntityForm area="knowledge" path="faqs" method="POST" fields={faqFields} initial={{ scope: "general", published: true, sort: 0 }} resetOnSave submitLabel="Add question" />)}
        </div>
      </Section>
      <Section title="Categories">
        <div className="flex flex-col gap-3">
          {categories.map((c) => box(c.name, undefined, <EntityForm area="knowledge" path={`categories/${c.id}`} method="PUT" fields={catFields} initial={c} />, c.id))}
          {box("Add a category", undefined, <EntityForm area="knowledge" path="categories" method="POST" fields={catFields} initial={{ sort: 0 }} resetOnSave submitLabel="Add category" />)}
        </div>
      </Section>
    </>
  );
}
