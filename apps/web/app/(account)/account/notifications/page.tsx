import type { Metadata } from "next";
import { EmptyState, Icon } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import type { NotificationEntry } from "@/lib/auth/types";
import { Section } from "@/components/auth/PageHeader";
import { markNotificationsReadAction } from "../actions";
import { removeDeviceAction } from "../notification-actions";
import { PreferencesForm, WhatsappCard, type PrefData } from "./Preferences";

export const metadata: Metadata = { title: "Notifications" };

export default async function NotificationsPage() {
  const [res, prefs] = await Promise.all([backend<NotificationEntry[]>("/auth/notifications", { auth: "customer" }), backend<PrefData & { push: { devices: { id: string; platform: string; label: string | null; last_seen_at: string | null }[] } }>("/auth/notification-preferences", { auth: "customer" })]);
  const list = res.ok ? res.data : [];
  const unread = res.ok ? Number(res.meta.unread ?? 0) : 0;
  return (
    <>
      <PageHeader title="Notifications" description="Security alerts and account messages. Important ones are also emailed to you."
        action={unread ? <form action={markNotificationsReadAction}><button type="submit" className="type-label h-10 rounded-md border border-line px-4 text-ink hover:bg-surface-sunken">Mark all as read</button></form> : null} />
      {list.length ? (
        <ul className="divide-y divide-line rounded-xl border border-line bg-surface">
          {list.map((n) => (
            <li key={n.id} className="flex items-start justify-between gap-4 px-5 py-4">
              <p className={`type-body-md ${n.read ? "text-ink-muted" : "text-ink"}`}>{!n.read ? <span className="mr-2 inline-block size-2 rounded-full bg-primary align-middle" aria-label="Unread" /> : null}{n.title}</p>
              <span className="type-body-sm shrink-0 text-ink-subtle">{formatDateTime(n.at)}</span>
            </li>
          ))}
        </ul>
      ) : <EmptyState icon={<Icon name="notifications" />} title="You’re all caught up" description="New security alerts and account messages appear here." />}
      {prefs.ok ? (
        <>
          <div className="mt-10"><Section title="How we reach you" description="Choose the channel for each kind of message.">
            <PreferencesForm data={prefs.data} />
          </Section></div>
          <Section title="WhatsApp" description="Optional. Uses approved message templates only.">
            <WhatsappCard data={{ ...prefs.data.whatsapp, verified: prefs.data.sms.verified_phone }} available={Boolean(prefs.data.channels.find((c) => c.key === "whatsapp")?.available)} />
          </Section>
          <Section title="Push devices" description="Phones and browsers registered to receive push notifications.">
            {prefs.data.push.devices.length ? (
              <ul className="divide-y divide-line rounded-xl border border-line bg-surface">{prefs.data.push.devices.map((d) => (
                <li key={d.id} className="flex items-center justify-between gap-3 px-5 py-3"><span className="type-body-md text-ink">{d.label ?? d.platform}<span className="type-body-sm block text-ink-muted">{d.platform}{d.last_seen_at ? ` · last seen ${formatDateTime(d.last_seen_at)}` : ""}</span></span>
                  <form action={removeDeviceAction}><input type="hidden" name="device" value={d.id} /><button type="submit" className="type-label text-danger hover:underline">Remove</button></form></li>
              ))}</ul>
            ) : <p className="type-body-md text-ink-muted">No devices are registered. A device appears here once a NELSIS app on it signs in and you allow notifications.</p>}
          </Section>
        </>
      ) : null}
    </>
  );
}
