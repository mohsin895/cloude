import type { Metadata } from "next";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Notice } from "@/components/auth/Notice";
import { Table, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import type { OrgRoleCatalog } from "@/lib/auth/types";
import type { OauthClient } from "@/lib/developer/types";
import { getActiveOrg, portal } from "@/lib/portal/org";
import { DeveloperNav } from "../DeveloperNav";
import { OauthClientForm, OauthClientRow } from "../DeveloperForms";

export const metadata: Metadata = { title: "OAuth applications" };
export const dynamic = "force-dynamic";
const NOT_GRANTABLE = ["members.manage", "ownership.transfer", "org.delete", "api_tokens.manage"];

export default async function OauthApps() {
  const a = await getActiveOrg();
  if (!a) return null;
  if (!a.can("api_tokens.manage")) return <Notice tone="info">Owners and administrators manage OAuth applications.</Notice>;
  const [list, roles] = await Promise.all([portal<OauthClient[]>(a.org.id, "developer/oauth/clients"), backend<OrgRoleCatalog>("/organizations/roles", { auth: "customer" })]);
  if (!list.ok) return <Unavailable detail={list.problem.detail} />;
  return (
    <>
      <PageHeader title="OAuth applications" description="Let your own software, or a partner’s, act in this organisation without sharing a key. People approve exactly the scopes an app asks for, using the authorization-code flow with PKCE." />
      <DeveloperNav current="/oauth" />
      <Section title="Applications">
        <Table caption="OAuth applications" head={["Application", "Client ID", "Scopes", "Redirect URIs", "Tokens", ""]} empty={list.data.length ? undefined : "No applications yet."}>
          {list.data.map((c) => <OauthClientRow key={c.id} client={c} />)}
        </Table>
        <p className="type-body-sm mt-3 text-ink-muted">Send people to <code className="type-mono-sm">/account/developer/oauth/authorize?client_id=…&amp;redirect_uri=…&amp;scope=org.view services.view&amp;state=…&amp;code_challenge=…&amp;code_challenge_method=S256</code>, then exchange the code at <code className="type-mono-sm">POST /api/v1/oauth/token</code>.</p>
      </Section>
      <Section title="Register an application">
        <OauthClientForm grantable={a.org.permissions.filter((p) => !NOT_GRANTABLE.includes(p))} labels={roles.ok ? roles.data.permissions : {}} />
      </Section>
    </>
  );
}
