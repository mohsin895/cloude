import type { Metadata } from "next";
import { PageHeader } from "@/components/auth/PageHeader";
import { Unavailable } from "@/components/portal/Bits";
import { getActiveOrg, portal } from "@/lib/portal/org";
import type { Catalog } from "@/lib/developer/types";
import { DeveloperNav } from "../DeveloperNav";
import { CopyBlock } from "./CopyBlock";

export const metadata: Metadata = { title: "Code examples" };
export const dynamic = "force-dynamic";

export default async function Examples() {
  const a = await getActiveOrg();
  if (!a) return null;
  const r = await portal<Catalog>(a.org.id, "developer/catalog");
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  return (
    <>
      <PageHeader title="Code examples" description="Copy-ready requests in four languages, plus webhook signature checks. Replace the environment variables with your own values; keys and secrets are never filled in for you." />
      <DeveloperNav current="/examples" />
      <div className="grid gap-5">
        {r.data.examples.map((e) => <CopyBlock key={e.id} title={e.title} language={e.language} code={e.code.replaceAll("$ORG_ID", a.org.id).replaceAll("${orgId}", a.org.id).replaceAll("{org_id}", a.org.id)} />)}
      </div>
    </>
  );
}
