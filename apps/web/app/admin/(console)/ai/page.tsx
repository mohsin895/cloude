import type { Metadata } from "next";
import { PageHeader } from "@/components/auth/PageHeader";
import { AiNav } from "@/components/admin/AiNav";
import { backend } from "@/lib/auth/backend";
import { requireStaff } from "@/lib/auth/session";
import { StaffCopilot } from "./StaffCopilot";

export const metadata: Metadata = { title: "AI copilot" };
export const dynamic = "force-dynamic";

export default async function AiHome() {
  const me = await requireStaff("ai.use");
  const s = await backend<{ admin: { available: boolean }; infra: { available: boolean } }>("/staff/ai/status", { auth: "staff" });
  return (
    <>
      <PageHeader title="AI copilot" description="Business and infrastructure assistants with permission-scoped, read-only tools. Sensitive actions are only ever proposals that a person approves." />
      <AiNav active="/admin/ai" permissions={me.permissions} />
      <StaffCopilot adminAvailable={s.ok && s.data.admin.available} infraAvailable={s.ok && s.data.infra.available} permissions={me.permissions} canApprove={me.permissions.includes("ai.tools.approve")} />
    </>
  );
}
