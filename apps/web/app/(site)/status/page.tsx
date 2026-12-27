import type { Metadata } from "next";
import { getStatus, getStatusHistory } from "@/lib/api/endpoints";
import { pageMetadata } from "@/lib/seo";
import { PageHero } from "@/components/site/PageHero";
import { Section } from "@/components/site/Section";
import { ApiUnavailable } from "@/components/site/ApiUnavailable";
import { IncidentCard, STATE_LABEL, StateDot, fmt } from "./StatusBits";
import { SubscribeForm } from "./SubscribeForm";

// Rendered per request: a status page must never serve a stale "all clear" (or a build-time "unavailable"). The API fetches cache for 30 s.
export const dynamic = "force-dynamic";
export const metadata: Metadata = pageMetadata({ title: "Service Status", description: "Current incidents, planned maintenance and recent history for NELSIS CLOUD services.", path: "/status" });

export default async function StatusPage() {
  const [s, h] = await Promise.all([getStatus(), getStatusHistory()]);
  const open = s.ok ? new Set([...s.data.incidents, ...s.data.maintenance].map((i) => i.id)) : new Set<string>();
  const past = h.ok ? h.data.incidents.filter((i) => !open.has(i.id)) : [];
  return (
    <>
      <PageHero crumbs={[{ name: "Status", path: "/status" }]} eyebrow="Service status" title={s.ok ? (s.data.overall === "operational" ? "No incidents reported" : STATE_LABEL[s.data.overall]) : "Status unavailable"} lead="Incidents and maintenance are posted by our team as soon as we confirm them. This page is not an automated health check." illustration="managed" />
      <Section>
        {!s.ok ? <ApiUnavailable what="The status page" /> : (
          <div className="flex flex-col gap-12">
            {s.data.incidents.length ? <div><h2 className="type-heading-md mb-4 text-ink">Active incidents</h2><div className="flex flex-col gap-4">{s.data.incidents.map((i) => <IncidentCard key={i.id} i={i} link />)}</div></div> : null}
            {s.data.maintenance.length ? <div><h2 className="type-heading-md mb-4 text-ink">Planned maintenance</h2><div className="flex flex-col gap-4">{s.data.maintenance.map((i) => <IncidentCard key={i.id} i={i} link />)}</div></div> : null}
            <div>
              <h2 className="type-heading-md mb-4 text-ink">Services</h2>
              <ul className="divide-y divide-line rounded-xl border border-line bg-surface" data-testid="status-components">
                {s.data.components.map((c) => (
                  <li key={c.id} className="flex flex-wrap items-center justify-between gap-2 px-5 py-4"><div><p className="type-label text-ink">{c.name}</p>{c.description ? <p className="type-body-sm text-ink-muted">{c.description}</p> : null}</div><StateDot state={c.state} /></li>
                ))}
              </ul>
              <p className="type-body-sm mt-3 text-ink-subtle">{s.data.notice} Updated <time dateTime={s.data.generated_at}>{fmt(s.data.generated_at)}</time>.</p>
            </div>
            <div>
              <h2 className="type-heading-md mb-4 text-ink">Past incidents · last {h.ok ? h.data.days : 90} days</h2>
              {past.length ? <div className="flex flex-col gap-4">{past.map((i) => <IncidentCard key={i.id} i={i} link />)}</div> : <p className="type-body-md text-ink-muted">No incidents have been reported in this period.</p>}
            </div>
            <div><h2 className="type-heading-md mb-4 text-ink">Get updates by email</h2><SubscribeForm /></div>
          </div>
        )}
      </Section>
    </>
  );
}
