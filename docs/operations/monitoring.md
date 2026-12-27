# Monitoring, logging and alerting

## What is collected

| Signal | Source | Where to look |
|---|---|---|
| Is it up, how fast, certificate expiry | Prometheus **blackbox** probes of the web home page, `api/up` (liveness), `api/api/v1/health` (readiness: database and Redis; the web app has no health route of its own, the home page probe covers it) | Grafana → "NELSIS CLOUD operations" top row |
| Host CPU, memory, disk | node-exporter | dashboard rows 2–4 |
| Container memory, restarts | cAdvisor | "Container memory", alert `ContainerRestarting` |
| PostgreSQL: connections, transactions, WAL archive age | postgres-exporter (create a read-only `monitor` role) | alerts `PostgresDown`, `PostgresConnectionsHigh`, `WalArchiveStalled` |
| Redis memory and availability | redis-exporter | alerts `RedisDown`, `RedisMemoryHigh` |
| Application logs | Laravel `structured` channel writes JSON to stderr; nginx writes JSON access lines; Docker collects both; **Promtail → Loki** | Grafana → Explore, query `{service="api"} | json | level_name="ERROR"` |
| Queue health | Horizon (`horizon:snapshot` runs every 5 min) and the admin **Provisioning queue**, **Webhooks & retry queue** and **Integration center** health pages | admin console |
| Business health | admin **Overview** KPIs, payment and provider health jobs (`nelsis:payments:health`, integration health checks) alert staff inside the console | admin console |

**What is not collected:** the API does not export Prometheus application metrics (request rate by route, queue depth as a metric, payment success rate). Those need an exporter or OpenTelemetry instrumentation: listed in the QA report as pending. Until then application-level problems show up through logs, Horizon and the admin health pages, not through Prometheus alerts.

## Alert rules (deploy/monitoring/alert-rules.yml)

`EndpointDown` (critical, 3 min), `CertificateExpiring` (< 14 days), `SlowResponses` (> 2 s for 10 min), `PostgresDown`, `PostgresConnectionsHigh` (> 80 %), `WalArchiveStalled` (> 5 min, RPO risk), `RedisDown`, `RedisMemoryHigh`, `DiskFillingUp` (< 15 % free), `ContainerRestarting`, `HighMemory`. Each critical rule carries a runbook pointer. Alerts go to e-mail through Alertmanager; add a pager or chat receiver before launch.

## Dashboard

`deploy/monitoring/grafana/dashboards/nelsis-ops.json` is provisioned automatically: 13 panels (availability, latency, certificate days, WAL age, CPU, PostgreSQL connections and commits, Redis memory, container memory, disk, application errors from logs, nginx 5xx from logs, recent error log lines). It has been validated as JSON, **not rendered in a live Grafana**; expect to adjust queries once real metrics exist.

## Access

Grafana, Prometheus and Alertmanager are not published on any port. Use `ssh -L 3000:grafana:3000 …` through a host port mapping you add temporarily, or put them behind an authenticated reverse proxy on a separate host name.

## Log hygiene

Logs never contain credentials or payment data by design (Phase 17/18 tests check this for the integration and API logs). Retention in Loki: 30 days. Audit trails that must be kept longer live in the database (`audit_logs`, `integration_logs`), not in Loki.
