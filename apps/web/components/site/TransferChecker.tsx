"use client";
import * as React from "react";
import { Alert, Button, Field, Input, formatMinor } from "@nelsis/ui";
import type { TransferCheckResult } from "@/lib/api/types";
import { useCurrency } from "./CurrencyProvider";
import { AddDomainButton } from "./AddDomainButton";


export function TransferChecker() {
  const { currency } = useCurrency();
  const [domain, setDomain] = React.useState("");
  const [code, setCode] = React.useState("");
  const [busy, setBusy] = React.useState(false);
  const [result, setResult] = React.useState<TransferCheckResult | null>(null);
  const [error, setError] = React.useState<string | null>(null);

  async function check(e: React.FormEvent) {
    e.preventDefault();
    setError(null); setResult(null);
    if (!domain.trim()) { setError("Enter the domain you want to transfer, for example example.com."); return; }
    setBusy(true);
    try {
      const res = await fetch("/api/domains/transfer", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ domain }) });
      const body = (await res.json()) as TransferCheckResult & { message?: string };
      if (!res.ok) setError(body.message ?? "The check failed. Please try again.");
      else setResult(body);
    } catch {
      setError("We couldn't reach the domain service. Please try again.");
    } finally { setBusy(false); }
  }

  const price = result?.prices.find((p) => p.currency === currency) ?? result?.prices[0];
  return (
    <div className="flex flex-col gap-4">
      <form onSubmit={check} className="flex flex-col gap-3 sm:flex-row sm:items-end">
        <Field label="Domain to transfer" error={error ?? undefined} className="flex-1">
          <Input value={domain} onChange={(e) => setDomain(e.target.value)} placeholder="example.com" mono autoComplete="off" spellCheck={false} size="lg" />
        </Field>
        <Button type="submit" size="lg" loading={busy} className={error ? "sm:mb-7" : undefined}>Check eligibility</Button>
      </form>
      <Field label="Authorization (EPP) code" hint="From your current registrar. It is sent encrypted, kept only until the registrar accepts it, and never shown again." className="max-w-md">
        <Input value={code} onChange={(e) => setCode(e.target.value)} type="password" name="auth_code" autoComplete="off" spellCheck={false} mono maxLength={128} placeholder="Paste the code" />
      </Field>
      <div aria-live="polite">
        {result ? (
          result.eligible ? (
            <Alert tone="success" title={`${result.domain} can be transferred`} action={<AddDomainButton domain={result.domain} kind="domain_transfer" authCode={code} label={`Start transfer${price ? ` · ${formatMinor(price.transfer_minor, price.currency, { decimals: price.currency === "BDT" ? 0 : 2 })}` : ""}`} />}>
              <ul className="list-disc pl-5">{result.reasons.map((r) => <li key={r}>{r}</li>)}</ul>
            </Alert>
          ) : (
            <Alert tone="warning" title={result.prices.length ? `Check ${result.domain} before you transfer` : `${result.domain} can't be transferred online`}
              action={result.prices.length ? <AddDomainButton domain={result.domain} kind="domain_transfer" authCode={code} label="Start transfer" /> : undefined}>
              <ul className="list-disc pl-5">{result.reasons.map((r) => <li key={r}>{r}</li>)}</ul>
            </Alert>
          )
        ) : null}
      </div>
    </div>
  );
}
