import type { Metadata } from "next";
import { Badge, Button } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { SecurityTabs } from "@/components/portal/SecurityTabs";
import { backend } from "@/lib/auth/backend";
import { authMethodLabel, formatDate, formatDateTime } from "@/lib/auth/format";
import { requireCustomer } from "@/lib/auth/session";
import type { Device, Session } from "@/lib/auth/types";
import { revokeDeviceAction, revokeOtherSessionsAction, revokeSessionAction, untrustDeviceAction } from "../actions";
import { DeviceRename } from "./DeviceRename";

export const metadata: Metadata = { title: "Sessions & devices" };

export default async function SessionsPage() {
  await requireCustomer("/account/sessions");
  const [sessions, devices] = await Promise.all([
    backend<Session[]>("/auth/sessions", { auth: "customer" }),
    backend<Device[]>("/auth/devices", { auth: "customer" }),
  ]);
  const list = sessions.ok ? sessions.data : [];
  const others = list.filter((s) => !s.current).length;

  return (
    <>
      <PageHeader title="Security center" description="Where your account is signed in. If you don’t recognise something, sign it out and change your password." />
      <SecurityTabs current="/account/sessions" />

      <Section title="Active sessions" action={others > 0 ? <form action={revokeOtherSessionsAction}><Button type="submit" size="sm" variant="secondary">Sign out all other sessions</Button></form> : null}>
        <ul className="divide-y divide-line" data-testid="sessions">
          {list.map((s) => (
            <li key={s.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
              <div className="min-w-0">
                <p className="type-label text-ink">{s.label} {s.current ? <Badge tone="success" className="ml-1">This session</Badge> : null}</p>
                <p className="type-body-sm text-ink-muted">{authMethodLabel(s.auth_method)} · {s.ip_address ?? "unknown IP"} · last active {formatDateTime(s.last_used_at ?? s.created_at)}</p>
              </div>
              {!s.current ? <form action={revokeSessionAction}><input type="hidden" name="id" value={s.id} /><Button type="submit" size="sm" variant="ghost">Sign out</Button></form> : null}
            </li>
          ))}
        </ul>
      </Section>

      <Section title="Devices" description="Browsers that have signed in to your account. Removing one signs it out and makes the next sign-in from it count as new.">
        {devices.ok && devices.data.length > 0 ? (
          <ul className="divide-y divide-line" data-testid="devices">
            {devices.data.map((d) => (
              <li key={d.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
                <div className="min-w-0">
                  <p className="type-label text-ink">
                    {d.label}
                    {d.current ? <Badge tone="success" className="ml-2">This device</Badge> : null}
                    {d.trusted ? <Badge tone="info" className="ml-2">Trusted until {formatDate(d.trusted_until)}</Badge> : null}
                  </p>
                  <p className="type-body-sm text-ink-muted">First seen {formatDate(d.first_seen_at)} · last seen {formatDateTime(d.last_seen_at)} · {d.last_ip ?? "unknown IP"} · {d.active_sessions} active session{d.active_sessions === 1 ? "" : "s"}</p>
                </div>
                <div className="flex flex-wrap items-center gap-1">
                  <DeviceRename id={d.id} label={d.label} />
                  {d.trusted ? <form action={untrustDeviceAction}><input type="hidden" name="id" value={d.id} /><Button type="submit" size="sm" variant="ghost">Stop trusting</Button></form> : null}
                  {!d.current ? <form action={revokeDeviceAction}><input type="hidden" name="id" value={d.id} /><Button type="submit" size="sm" variant="ghost" className="text-danger">Remove</Button></form> : null}
                </div>
              </li>
            ))}
          </ul>
        ) : <p className="type-body-sm text-ink-muted">No devices recorded yet.</p>}
      </Section>
    </>
  );
}
