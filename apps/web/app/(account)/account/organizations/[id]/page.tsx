import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { Badge, Button } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { backend } from "@/lib/auth/backend";
import { formatDate, formatDateTime, ROLE_LABEL } from "@/lib/auth/format";
import { requireCustomer } from "@/lib/auth/session";
import type { OrgApiToken, OrgDetail, OrgInvitation, OrgMember, OrgRoleCatalog, SocialAccounts } from "@/lib/auth/types";
import { revokeApiTokenAction } from "../../actions";
import { ApiTokenForm, InvitationsList, InviteForm, LeaveOrganization, MembersTable, OrgDetailsForm, TransferOwnership } from "./OrgForms";

export const metadata: Metadata = { title: "Organisation" };

/* Scopes an API token may never carry (mirrors the API rule). */
const NOT_GRANTABLE = ["members.manage", "ownership.transfer", "org.delete", "api_tokens.manage"];

export default async function OrganizationPage({ params, searchParams }: { params: Promise<{ id: string }>; searchParams: Promise<{ joined?: string }> }) {
  const { id } = await params;
  await requireCustomer(`/account/organizations/${id}`);
  const { joined } = await searchParams;
  const org = await backend<OrgDetail>(`/organizations/${id}`, { auth: "customer" });
  if (!org.ok) notFound();
  const o = org.data;
  const can = (p: string) => o.permissions.includes(p);

  const [members, invitations, tokens, catalog, social] = await Promise.all([
    can("members.view") ? backend<OrgMember[]>(`/organizations/${id}/members`, { auth: "customer" }) : null,
    can("members.view") ? backend<OrgInvitation[]>(`/organizations/${id}/invitations`, { auth: "customer" }) : null,
    can("api_tokens.manage") ? backend<OrgApiToken[]>(`/organizations/${id}/api-tokens`, { auth: "customer" }) : null,
    backend<OrgRoleCatalog>("/organizations/roles", { auth: "customer" }),
    o.role === "owner" ? backend<SocialAccounts>("/auth/social-accounts", { auth: "customer" }) : null,
  ]);
  const memberList = members?.ok ? members.data : [];

  return (
    <>
      <p className="type-body-sm mb-2"><Link href="/account/organizations" className="text-primary hover:underline">← Organisations</Link></p>
      <PageHeader title={o.name} description={<>Your role: <Badge tone={o.role === "owner" ? "primary" : "neutral"}>{ROLE_LABEL[o.role]}</Badge> · {o.member_count} member{o.member_count === 1 ? "" : "s"} · billing in {o.default_currency}</>} />
      {joined ? <Notice tone="success" className="mb-6">You joined {o.name}.</Notice> : null}

      {can("org.manage") ? <Section title="Details"><OrgDetailsForm org={o} /></Section> : null}

      {can("members.view") ? (
        <Section title="Team members" description="Owners and administrators manage the team. Billing and technical members see only what their role needs.">
          <MembersTable orgId={id} members={memberList} myRole={o.role} />
        </Section>
      ) : null}

      {can("members.manage") ? (
        <Section title="Invite someone" description="They’ll get an email with a link that works for 7 days. Each person signs in with their own account.">
          <InviteForm orgId={id} myRole={o.role} />
          <div className="mt-6"><InvitationsList orgId={id} invitations={invitations?.ok ? invitations.data : []} /></div>
        </Section>
      ) : null}

      {can("api_tokens.manage") ? (
        <Section title="API tokens" description="For scripts and integrations. Each token works only for this organisation, carries only the permissions you choose and always expires.">
          {tokens?.ok && tokens.data.length > 0 ? (
            <ul className="mb-6 divide-y divide-line" data-testid="api-tokens">
              {tokens.data.map((t) => (
                <li key={t.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
                  <div>
                    <p className="type-label text-ink">{t.name}{t.expired ? <Badge tone="warning" className="ml-2">Expired</Badge> : null}</p>
                    <p className="type-body-sm text-ink-muted">{t.scopes.join(", ")} · by {t.created_by ?? "—"} · expires {formatDate(t.expires_at)} · last used {formatDateTime(t.last_used_at)}</p>
                  </div>
                  <form action={revokeApiTokenAction}><input type="hidden" name="org" value={id} /><input type="hidden" name="token" value={t.id} /><Button type="submit" size="sm" variant="ghost" className="text-danger">Revoke</Button></form>
                </li>
              ))}
            </ul>
          ) : null}
          <ApiTokenForm orgId={id} grantable={o.permissions.filter((p) => !NOT_GRANTABLE.includes(p))} labels={catalog.ok ? catalog.data.permissions : {}} />
        </Section>
      ) : null}

      {o.role === "owner" ? (
        <Section title="Transfer ownership" description="Make another member the owner. Ownership includes closing the organisation and managing administrators.">
          <TransferOwnership orgId={id} members={memberList} hasPassword={social?.ok ? social.data.has_password : true} />
        </Section>
      ) : (
        <Section title="Leave organisation" description="You’ll lose access to its services, invoices and tickets. An administrator can invite you again.">
          <LeaveOrganization orgId={id} />
        </Section>
      )}
    </>
  );
}
