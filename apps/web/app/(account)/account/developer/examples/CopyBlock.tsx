"use client";
import * as React from "react";
import { Button } from "@nelsis/ui";

export function CopyBlock({ title, language, code }: { title: string; language: string; code: string }) {
  const [copied, setCopied] = React.useState(false);
  return (
    <figure className="rounded-lg border border-line bg-surface">
      <figcaption className="flex items-center justify-between border-b border-line px-4 py-2"><span className="type-label text-ink">{title} <span className="type-body-sm text-ink-muted">· {language}</span></span>
        <Button size="sm" variant="ghost" onClick={() => { void navigator.clipboard.writeText(code); setCopied(true); setTimeout(() => setCopied(false), 1500); }}>{copied ? "Copied" : "Copy"}</Button></figcaption>
      <pre className="type-mono-sm overflow-x-auto p-4 text-ink"><code>{code}</code></pre>
    </figure>
  );
}
