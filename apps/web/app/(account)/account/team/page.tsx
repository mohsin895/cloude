import { redirect } from "next/navigation";
import { getActiveOrg } from "@/lib/portal/org";

/* Team management lives on the organisation page (members, roles, invitations, ownership). */
export default async function TeamPage() {
  const active = await getActiveOrg();
  redirect(active ? `/account/organizations/${active.org.id}` : "/account/organizations");
}
