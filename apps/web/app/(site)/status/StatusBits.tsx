import type { StatusIncident, StatusState } from "@/lib/api/types";

export const STATE_LABEL: Record<StatusState, string> = { operational: "No incident reported", maintenance: "Under maintenance", degraded: "Degraded performance", partial_outage: "Partial outage", major_outage: "Major outage" };
const TONE: Record<StatusState, string> = { operational: "bg-success", maintenance: "bg-info", degraded: "bg-warning", partial_outage: "bg-warning", major_outage: "bg-danger" };

export function StateDot({ state }: { state: StatusState }) {
  // The label always accompanies the colour, so the state never depends on colour alone.
  return <span className="inline-flex items-center gap-2"><span aria-hidden="true" className={`size-2.5 rounded-full ${TONE[state]}`} /><span className="type-body-sm text-ink">{STATE_LABEL[state]}</span></span>;
}

export const fmt = (iso: string | null) => (iso ? new Intl.DateTimeFormat("en-GB", { dateStyle: "medium", timeStyle: "short", timeZone: "UTC" }).format(new Date(iso)) + " UTC" : "—");

export function IncidentCard({ i, link }: { i: StatusIncident; link?: boolean }) {
  return (
    <article className="rounded-xl border border-line bg-surface p-5" data-testid="status-incident">
      <header className="flex flex-wrap items-start justify-between gap-2">
        <h3 className="type-heading-sm text-ink">{link ? <a href={`/status/incidents/${i.id}`} className="hover:underline">{i.title}</a> : i.title}</h3>
        <span className="type-label rounded-full bg-surface-sunken px-3 py-1 text-ink">{i.status.replaceAll("_", " ")}</span>
      </header>
      <p className="type-body-sm mt-1 text-ink-muted">{i.kind === "maintenance" ? `Window: ${fmt(i.started_at)} to ${fmt(i.scheduled_end_at)}` : `Started ${fmt(i.started_at)}${i.resolved_at ? ` · resolved ${fmt(i.resolved_at)}` : ""}`}{i.components.length ? ` · Affects ${i.components.map((c) => c.name).join(", ")}` : ""}</p>
      <ol className="mt-4 flex flex-col gap-3 border-l border-line pl-4" aria-label="Updates">
        {i.updates.map((u, k) => (
          <li key={k}><p className="type-label text-ink">{u.status.replaceAll("_", " ")} <time className="type-body-sm font-normal text-ink-subtle" dateTime={u.at}>{fmt(u.at)}</time></p><p className="type-body-md whitespace-pre-wrap text-ink-muted">{u.body}</p></li>
        ))}
      </ol>
    </article>
  );
}
