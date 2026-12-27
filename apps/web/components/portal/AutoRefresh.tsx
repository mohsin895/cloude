"use client";
import * as React from "react";
import { useRouter } from "next/navigation";

/** Re-renders the page every few seconds, up to a limit (used while a payment is being confirmed). */
export function AutoRefresh({ seconds, max = 24 }: { seconds: number; max?: number }) {
  const router = useRouter();
  React.useEffect(() => {
    let n = 0;
    const t = setInterval(() => { n += 1; if (n > max) clearInterval(t); else router.refresh(); }, seconds * 1000);
    return () => clearInterval(t);
  }, [router, seconds, max]);
  return null;
}
