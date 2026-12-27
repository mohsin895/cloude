import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader } from "@/components/auth/PageHeader";
import { Back, Pager, Table, Toolbar, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { Pagination } from "@/lib/portal/types";

export const metadata: Metadata = { title: "Chat history" };
export const dynamic = "force-dynamic";
type Row = { id: string; visitor_name: string; visitor_email: string | null; topic: string | null; rating: number | null; ended_by: string | null; end_reason: string | null; created_at: string; ended_at: string | null; ticket_id: string | null; agent: string | null; department: string | null };

export default async function ChatHistory({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  await requireStaff("chat.agent");
  const q = await searchParams;
  const qs = new URLSearchParams(Object.entries({ page: q.page, search: q.search }).filter((e): e is [string, string] => Boolean(e[1])));
  const r = await backend<Row[]>(`/staff/chat/history?${qs}`, { auth: "staff" });
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  return (
    <>
      <Back href="/admin/chat" label="Live chat" />
      <PageHeader title="Chat history" description="Ended conversations, newest first." />
      <Toolbar base="/admin/chat/history" current={q} search="Search name, email or topic" />
      <Table caption="Ended chats" head={["Started", "Visitor", "Agent", "Rating", "Ended", ""]} empty={r.data.length ? undefined : "No ended chats."}>
        {r.data.map((c) => <tr key={c.id}><td className="whitespace-nowrap">{formatDateTime(c.created_at)}</td><td>{c.visitor_name}<span className="type-body-sm block text-ink-muted">{c.visitor_email ?? "—"}{c.topic ? ` · ${c.topic}` : ""}</span></td><td>{c.agent ?? "—"}<span className="type-body-sm block text-ink-muted">{c.department}</span></td><td>{c.rating ? `${c.rating}/5` : "—"}</td><td>{c.ended_by ?? "—"}{c.end_reason ? <span className="type-body-sm block text-ink-muted">{c.end_reason.replaceAll("_", " ")}</span> : null}</td><td>{c.ticket_id ? <Link href={`/admin/support/${c.ticket_id}`} className="text-primary hover:underline">Ticket</Link> : <Link href={`/admin/chat?open=${c.id}`} className="text-primary hover:underline">View</Link>}</td></tr>)}
      </Table>
      <Pager base="/admin/chat/history" current={q} pagination={r.meta.pagination as Pagination | undefined} />
    </>
  );
}
