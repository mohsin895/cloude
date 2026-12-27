"use client";
import * as React from "react";
import { Button } from "@nelsis/ui";

export function ConfirmButton({ label, run }: { label: string; run: () => Promise<{ ok: boolean; message: string }> }) {
  const [res, setRes] = React.useState<{ ok: boolean; message: string } | null>(null);
  const [pending, start] = React.useTransition();
  return (
    <div className="mt-6">
      {res ? <p role="status" className={`type-body-md ${res.ok ? "text-ink" : "text-danger"}`}>{res.message}</p> : <Button type="button" loading={pending} onClick={() => start(async () => setRes(await run()))}>{label}</Button>}
    </div>
  );
}
