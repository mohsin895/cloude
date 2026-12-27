import "server-only";

/* Per-IP token bucket. In-memory, so it protects a single instance; with several instances
   Laravel's own rate limiter (Redis-backed) remains the authoritative limit. */
const buckets = new Map<string, { tokens: number; at: number }>();

export function rateLimit(key: string, { capacity = 10, refillPerSec = 0.5 } = {}): boolean {
  const now = Date.now();
  const b = buckets.get(key) ?? { tokens: capacity, at: now };
  b.tokens = Math.min(capacity, b.tokens + ((now - b.at) / 1000) * refillPerSec);
  b.at = now;
  if (b.tokens < 1) { buckets.set(key, b); return false; }
  b.tokens -= 1;
  buckets.set(key, b);
  if (buckets.size > 5000) for (const [k, v] of buckets) if (now - v.at > 600_000) buckets.delete(k);
  return true;
}

export function clientIp(h: Headers): string {
  return h.get("x-forwarded-for")?.split(",")[0]?.trim() || h.get("x-real-ip") || "unknown";
}
