import type { Metadata } from "next";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm, type FieldDef } from "@/components/admin/EntityForm";
import { AiNav } from "@/components/admin/AiNav";
import { Status, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";

export const metadata: Metadata = { title: "AI configuration" };
export const dynamic = "force-dynamic";

type Config = {
  providers: { id: string; slug: string; label: string; kind: string; base_url: string | null; has_credentials: boolean; enabled: boolean; tested_at: string | null; test_ok: boolean | null; test_note: string | null }[];
  models: { id: string; provider_id: string; model: string; label: string; currency: string; input_per_million: string; output_per_million: string; max_output_tokens: number; context_tokens: number | null; temperature: string; enabled: boolean }[];
  assignments: { audience: string; model_id: string; enabled: boolean }[];
  limits: { id: string; scope: string; scope_key: string; period: string; max_requests: number | null; max_tokens: number | null; max_cost: string | null }[];
  policies: { action: string; enabled: boolean; approver: string; staff_permission: string | null; max_per_day: number }[];
  prompt_keys: string[]; provider_kinds: string[];
};
type Prompt = { id: string; version: number; title: string; body: string; status: string; created_at: string };

const POLICY_TEXT: Record<string, string> = {
  "ticket.create": "Open a support ticket the customer reviewed and confirmed",
  "ticket.triage": "Change a ticket’s priority or department (staff approval)",
  "server.reboot": "Gracefully reboot a customer server through the platform’s compute operation (staff approval, needs services.manage)",
};
const AUDIENCES = [["customer", "Customer assistant"], ["admin", "Business assistant (staff)"], ["infra", "Infrastructure assistant (staff)"]];

function Edit({ title, meta, children }: { title: string; meta?: string; children: React.ReactNode }) {
  return <details className="rounded-lg border border-line bg-surface"><summary className="type-label cursor-pointer px-4 py-3 text-ink">{title}{meta ? <span className="type-body-sm ml-2 font-normal text-ink-muted">{meta}</span> : null}</summary><div className="border-t border-line p-4">{children}</div></details>;
}

export default async function AiConfig() {
  const me = await requireStaff("ai.manage");
  const r = await backend<Config>("/staff/ai/config", { auth: "staff" });
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  const c = r.data;
  const prompts = await Promise.all(c.prompt_keys.map(async (k) => [k, await backend<Prompt[]>(`/staff/ai/prompts/${k}`, { auth: "staff" })] as const));
  const providerOptions = c.providers.map((p) => ({ value: p.id, label: p.label }));
  const modelOptions = c.models.map((m) => ({ value: m.id, label: `${m.label} (${m.model})` }));
  const providerFields: FieldDef[] = [
    { name: "label", label: "Name", type: "text", required: true, width: "half" }, { name: "slug", label: "Slug", type: "text", required: true, width: "half", hint: "Lowercase letters, digits, dashes." },
    { name: "kind", label: "Type", type: "select", required: true, width: "half", options: c.provider_kinds.map((k) => ({ value: k, label: k === "openai_compatible" ? "OpenAI-compatible (chat completions)" : k === "anthropic" ? "Anthropic (Messages API)" : "Scripted (testing only)" })) },
    { name: "base_url", label: "Base URL (optional)", type: "text", width: "half", hint: "HTTPS only. Leave empty for the vendor default." },
    { name: "api_key", label: "API key", type: "text", width: "full", hint: "Write-only: stored encrypted, never shown again, never sent to a browser. Leave empty to keep the current key. Saving new access details switches the provider off until it passes a connection test." },
  ];
  const modelFields: FieldDef[] = [
    { name: "provider_id", label: "Provider", type: "select", required: true, options: providerOptions, width: "half" }, { name: "model", label: "Model id", type: "text", required: true, width: "half", hint: "Exactly as the provider names it." },
    { name: "label", label: "Label", type: "text", required: true, width: "third" }, { name: "currency", label: "Price currency", type: "text", required: true, width: "third", placeholder: "USD" }, { name: "max_output_tokens", label: "Max output tokens", type: "number", required: true, width: "third" },
    { name: "input_per_million", label: "Price per 1M input tokens", type: "money", required: true, width: "third", hint: "From your provider’s price list." }, { name: "output_per_million", label: "Price per 1M output tokens", type: "money", required: true, width: "third" },
    { name: "temperature", label: "Temperature (0–1.5)", type: "number", required: true, width: "third" }, { name: "enabled", label: "Enabled", type: "checkbox", width: "third" },
  ];
  const limitFields: FieldDef[] = [
    { name: "scope", label: "Applies to", type: "select", required: true, width: "third", options: [{ value: "global", label: "Everything" }, { value: "audience", label: "One assistant (customer / admin / infra)" }, { value: "organization", label: "An organisation (id, or * for each)" }, { value: "actor", label: "A person (id, or * for each)" }] },
    { name: "scope_key", label: "Key", type: "text", width: "third", hint: "customer, admin or infra; an id; or * for “each”." }, { name: "period", label: "Period", type: "select", required: true, width: "third", options: [{ value: "day", label: "Per day (UTC)" }, { value: "month", label: "Per month (UTC)" }] },
    { name: "max_requests", label: "Max requests", type: "number", width: "third" }, { name: "max_tokens", label: "Max tokens", type: "number", width: "third" }, { name: "max_cost", label: "Max cost", type: "money", width: "third", hint: "In the models’ price currency. Checked before each call, so one call can overshoot slightly." },
  ];
  const modelName = (id: string) => c.models.find((m) => m.id === id)?.label ?? "—";
  return (
    <>
      <PageHeader title="AI configuration" description="Providers, models, who uses which model, usage limits, execution policies and prompts. Every change is written to the audit log." />
      <AiNav active="/admin/ai/config" permissions={me.permissions} />

      <Section title="Providers" description="A provider is unusable until a real test call has succeeded. Credentials are write-only.">
        <div className="flex flex-col gap-3">
          {c.providers.map((p) => (
            <Edit key={p.id} title={p.label} meta={`${p.kind} · ${p.has_credentials ? "key stored" : "no key"} · ${p.enabled ? "enabled" : "disabled"}`}>
              <p className="type-body-sm mb-3 text-ink-muted" data-testid="provider-test">{p.test_ok === null ? "Not tested yet." : p.test_ok ? "Last test passed" : "Last test failed"}{p.tested_at ? ` · ${formatDateTime(p.tested_at)}` : ""}{p.test_note ? ` · ${p.test_note}` : ""}</p>
              <div className="mb-4 flex flex-wrap gap-2">
                <ActionButton area="ai" path={`providers/${p.id}/test`} label="Run connection test" variant="secondary" confirm="This makes one real, tiny request to the provider with the first model you added for it." />
                {p.enabled ? <ActionButton area="ai" path={`providers/${p.id}/enable`} body={{ enabled: false }} label="Disable" /> : <ActionButton area="ai" path={`providers/${p.id}/enable`} body={{ enabled: true }} label="Enable" variant="primary" />}
              </div>
              <EntityForm area="ai" fields={providerFields} initial={{ ...p, api_key: "" }} path={`providers/${p.id}`} method="PUT" />
            </Edit>
          ))}
          <Edit title="Add provider"><EntityForm area="ai" fields={providerFields} path="providers" method="POST" submitLabel="Add provider" resetOnSave /></Edit>
        </div>
      </Section>

      <Section title="Models and prices" description="Prices drive the cost figures. Enter them from your provider’s price list; they are never guessed.">
        <div className="flex flex-col gap-3">
          {c.models.map((m) => <Edit key={m.id} title={m.label} meta={`${m.model} · ${m.input_per_million}/${m.output_per_million} ${m.currency} per 1M tokens · ${m.enabled ? "enabled" : "disabled"}`}><EntityForm area="ai" fields={modelFields} initial={m} path={`models/${m.id}`} method="PUT" /></Edit>)}
          <Edit title="Add model"><EntityForm area="ai" fields={modelFields} path="models" method="POST" submitLabel="Add model" resetOnSave /></Edit>
        </div>
      </Section>

      <Section title="Who uses which model" description="With no model assigned (or a provider not yet tested) the assistant answers “unavailable”. It never falls back to canned answers.">
        <div className="flex flex-col gap-3">
          {AUDIENCES.map(([a, label]) => {
            const cur = c.assignments.find((x) => x.audience === a);
            return <Edit key={a} title={label} meta={cur ? `${modelName(cur.model_id)} · ${cur.enabled ? "on" : "off"}` : "not assigned"}><EntityForm area="ai" fields={[{ name: "model_id", label: "Model", type: "select", required: true, options: modelOptions, width: "half" }, { name: "enabled", label: "On", type: "checkbox", width: "half" }]} initial={{ model_id: cur?.model_id ?? "", enabled: cur?.enabled ?? true }} path={`assignments/${a}`} method="PUT" /></Edit>;
          })}
        </div>
      </Section>

      <Section title="Usage limits" description="Checked before every model call. “*” as the key applies the limit to each organisation or person separately.">
        <ul className="mb-3 flex flex-col gap-1">
          {c.limits.map((l) => <li key={l.id} className="type-body-sm flex flex-wrap items-center gap-2 text-ink"><span>{l.scope}{l.scope_key ? ` ${l.scope_key}` : ""} · {l.period}: {[l.max_requests !== null ? `${l.max_requests} requests` : null, l.max_tokens !== null ? `${l.max_tokens} tokens` : null, l.max_cost !== null ? `cost ${l.max_cost}` : null].filter(Boolean).join(", ") || "no cap"}</span><ActionButton area="ai" path={`limits/${l.id}`} method="DELETE" label="Remove" confirm="Remove this limit?" /></li>)}
        </ul>
        <Edit title="Add or change a limit"><EntityForm area="ai" fields={limitFields} path="limits" method="PUT" submitLabel="Save limit" /></Edit>
      </Section>

      <Section title="Execution policies" description="What a person may approve the assistant to do. Each action is a fixed, validated platform operation: there is no way to run a command or script. An action that is off cannot be executed even if someone approves it.">
        <div className="flex flex-col gap-3">
          {c.policies.map((p) => (
            <Edit key={p.action} title={p.action} meta={`${p.enabled ? "ON" : "off"} · ${p.approver} approves · max ${p.max_per_day}/day`}>
              <p className="type-body-sm mb-3 text-ink-muted">{POLICY_TEXT[p.action] ?? p.action}{p.staff_permission ? ` · approver also needs ${p.staff_permission}` : ""}</p>
              <EntityForm area="ai" fields={[{ name: "enabled", label: "Enabled", type: "checkbox", width: "half" }, { name: "max_per_day", label: "Max executions per day", type: "number", width: "half" }]} initial={p} path={`policies/${p.action}`} method="PUT" />
            </Edit>
          ))}
        </div>
      </Section>

      <Section title="Prompts" description="Versioned. A new version is a draft until you activate it; the safety rules are added by the system and cannot be edited out. Your text must contain {{rules}}.">
        <div className="flex flex-col gap-3">
          {prompts.map(([key, res]) => (
            <Edit key={key} title={key} meta={res.ok ? `active v${res.data.find((p) => p.status === "active")?.version ?? "?"}` : ""}>
              {res.ok ? (
                <>
                  <ul className="mb-4 flex flex-col gap-3">{res.data.map((p) => (
                    <li key={p.id} className="rounded-lg border border-line p-3"><p className="type-label flex flex-wrap items-center gap-2 text-ink">v{p.version} · {p.title} <Status value={p.status} /> {p.status === "draft" ? <ActionButton area="ai" path={`prompt-versions/${p.id}/activate`} label="Activate" variant="primary" confirm="Make this the live prompt? Takes effect for new questions immediately." /> : null}</p><pre className="type-body-sm mt-2 max-h-48 overflow-auto whitespace-pre-wrap text-ink-muted">{p.body}</pre></li>
                  ))}</ul>
                  <EntityForm area="ai" fields={[{ name: "title", label: "Version title", type: "text", required: true, width: "full" }, { name: "body", label: "Prompt text", type: "textarea", required: true, hint: "Must include {{rules}} exactly once where the system safety rules should appear." }]} initial={{ title: "", body: res.data[0]?.body ?? "" }} path={`prompts/${key}`} method="POST" submitLabel="Save as draft" />
                </>
              ) : <Unavailable detail={res.problem.detail} />}
            </Edit>
          ))}
        </div>
      </Section>
    </>
  );
}
