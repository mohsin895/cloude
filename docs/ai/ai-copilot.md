# AI Cloud Copilot (Phase 15)

Three assistants share one engine: **customer** (account portal, `/account/assistant`), **admin** (business) and **infra** (both in `/admin/ai`). Code: `apps/api/app/Modules/Ai`.

## Principles (enforced in code, covered by tests)

1. **The model only reads and proposes.** It can call *tools*. A tool is either a read tool (returns redacted, capped data) or a *proposal* tool (stores a row in `ai_tool_calls` with status `proposed`; nothing happens).
2. **Only a person executes.** `ActionExecutor::decide` is the single path to execution. It checks, in order: the action is whitelisted, its execution policy is enabled, the approver kind and permission, the per-day cap, expiry, then locks the row and writes an audit entry. A DB check constraint forbids status `executed` without `confirmed_at`.
3. **No commands.** The whitelisted actions are `ticket.create` (customer confirms), `ticket.triage` (staff, needs `ai.tools.approve` + `support.reply`) and `server.reboot` (staff, needs `ai.tools.approve` + `services.manage`, **policy disabled by default**, executed through the existing validated `ComputeOperations::enqueue` with idempotency key `ai-{callId}`). There is no code path that accepts, generates or runs a shell command, script or SQL, so an AI-generated command cannot reach any server.
4. **Data access is scoped by the server, not by the prompt.** Customer tools take the organisation from the authenticated session (never from model arguments) and require the user's own organisation permission (`ai.use` plus the tool's permission). Staff tools require the staff member's permissions. Tool results are passed through `Redactor` (secrets, tokens, card-like numbers, key=value credentials) and capped; audit rows keep metadata only, not the data read.
5. **No fake answers.** With no verified, enabled model assigned, the API returns `503 ai.unavailable` and the UI says so.
6. **Analytics are deterministic.** Anomaly detection (robust z-score on recent history), resource forecasting (linear trend with stated confidence) and churn indicators (weighted rule signals) are computed in code and labelled as such; the model only narrates figures it is given.

## Provider independence
`AiProviderContract::chat()` with adapters for the Anthropic Messages API and OpenAI-compatible chat completions (also usable for self-hosted gateways), and a `scripted` double for tests that is **refused in production**. A provider can only be enabled after a real connection test succeeds; changing its key or URL clears that proof and switches it off. Credentials are encrypted at rest, write-only, and never sent to a browser.

## Configuration (Admin → AI copilot → Configuration; `ai.manage`)
Providers, models with per-million-token prices, assignment of a model to each audience, usage limits, execution policies and versioned prompts. A prompt must contain `{{rules}}`; the system's safety rules are injected there and cannot be edited out. New prompt versions are drafts until activated.

## Limits and cost
Scopes: global, audience, organisation, actor; `*` as key means "each". Periods: day/month (UTC). Seeded defaults: monthly global cost cap, per-audience daily caps, per-organisation and per-person daily caps. Every call records tokens and cost (from the model's configured prices) in `ai_usage`; blocked calls are recorded too.

## Permissions
`ai.use` (use the assistants; staff support/billing roles and org owner/admin/billing/technical), `ai.view` (usage and audit), `ai.manage` (configuration), `ai.tools.approve` (approve proposals; super-admin only by default).

## What is NOT verified / known limits
- Provider adapters are tested with HTTP fakes only. API shapes were partly checked against vendor docs; **no real credentials were used here**. Run the connection test with real credentials before relying on a provider.
- No supplier cost data exists in the system, so "cost analysis" covers AI spend and allocated resources only, not margins.
- Churn is a transparent rule-based indicator, not a trained model. Anomaly detection and forecasts are simple statistics and say when data is insufficient.
- Limits are checked before a call, so one call can overshoot; the cost cap sums amounts across currencies.
- Prompt injection cannot be fully prevented in a language model; the defence is that a manipulated model still only has the caller's permissions and can only propose whitelisted actions that a person must approve.
- The customer chat is request/response (no streaming).

## Run
Pest: `DB_DATABASE=nelsis_test PGPASSWORD=nelsis DB_HOST=127.0.0.1 vendor/bin/pest tests/Feature/Ai` · Playwright: `PGPASSWORD=nelsis DB_HOST=127.0.0.1 bash e2e/run.sh tests/ai.spec.ts`
