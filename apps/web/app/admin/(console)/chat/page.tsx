import type { Metadata } from "next";
import { PageHeader } from "@/components/auth/PageHeader";
import { backend } from "@/lib/auth/backend";
import { requireStaff } from "@/lib/auth/session";
import { AgentConsole } from "./AgentConsole";

export const metadata: Metadata = { title: "Live chat" };
export const dynamic = "force-dynamic";

export default async function ChatConsole({ searchParams }: { searchParams: Promise<{ open?: string }> }) {
  await requireStaff("chat.agent");
  const q = await searchParams;
  const opts = await backend<{ departments: { id: string; name: string }[] }>("/support/options", { auth: null });
  return (
    <>
      <PageHeader title="Live chat" description="Set yourself online to take chats. Messages refresh every few seconds. Visitors who are not signed in are shown as unverified: never share account details with them." />
      <AgentConsole departments={opts.ok ? opts.data.departments : []} initialOpen={q.open && /^[0-9a-z]{26}$/.test(q.open) ? q.open : undefined} />
    </>
  );
}
