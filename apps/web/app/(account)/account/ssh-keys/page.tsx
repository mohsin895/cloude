import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { Notice } from "@/components/auth/Notice";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { DeleteKey, SshKeyForm } from "@/components/compute/ComputeForms";
import { Denied, Table, Unavailable } from "@/components/portal/Bits";
import { formatDateTime } from "@/lib/auth/format";
import type { SshKey } from "@/lib/compute/types";
import { getActiveOrg, portal } from "@/lib/portal/org";

export const metadata: Metadata = { title: "SSH keys" };
export const dynamic = "force-dynamic";

export default async function SshKeys() {
  const active = await getActiveOrg();
  if (!active) notFound();
  if (!active.can("services.view")) return <Denied what="SSH keys" />;
  const res = await portal<SshKey[]>(active.org.id, "ssh-keys");
  if (!res.ok) return <Unavailable detail={res.problem.detail} />;
  const manage = active.can("services.manage");
  return (
    <>
      <PageHeader title="SSH keys" description="Public keys you can install on new and reinstalled servers. We only store the public half." />
      <div className="grid gap-6 lg:grid-cols-2">
        <Section title="Your keys">
          <Table caption="SSH keys" head={["Name", "Type", "Fingerprint", "Added", ""]} empty={res.data.length ? undefined : "No keys yet."}>
            {res.data.map((k) => (
              <tr key={k.id} data-testid="ssh-key"><td>{k.name}</td><td>{k.algorithm}</td><td className="type-mono-sm break-all">{k.fingerprint}</td><td>{k.created_at ? formatDateTime(k.created_at) : "—"}</td>
                <td>{manage ? <DeleteKey id={k.id} name={k.name} /> : null}</td></tr>
            ))}
          </Table>
        </Section>
        {manage ? <Section title="Add a key"><SshKeyForm /></Section> : <Notice tone="info">Ask an owner or technical member to add keys.</Notice>}
      </div>
    </>
  );
}
