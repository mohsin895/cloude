/* HTTP security headers for the website. Kept in one module so a test can assert exactly what is sent.
   CSP limits: Next.js emits inline bootstrap scripts, so script-src keeps 'unsafe-inline'. A nonce-based policy needs a
   per-request proxy that makes every page dynamic, which would remove static rendering; the trade-off is recorded in
   docs/security/asvs-assessment.md. Everything else (frames, objects, base URI, forms, connections) is locked down. */

export type CspOptions = { dev?: boolean; ads?: boolean; cdn?: string };

const ADS_SCRIPT = ["https://www.googletagmanager.com", "https://www.google-analytics.com", "https://googleads.g.doubleclick.net", "https://www.googleadservices.com", "https://connect.facebook.net"];
const ADS_CONNECT = ["https://www.google-analytics.com", "https://*.google-analytics.com", "https://*.analytics.google.com", "https://www.googletagmanager.com", "https://googleads.g.doubleclick.net", "https://www.facebook.com", "https://connect.facebook.net"];
const ADS_IMG = ["https://www.google-analytics.com", "https://www.googletagmanager.com", "https://googleads.g.doubleclick.net", "https://www.google.com", "https://www.facebook.com"];
const ADS_FRAME = ["https://www.googletagmanager.com", "https://td.doubleclick.net"];

export function contentSecurityPolicy({ dev = false, ads = false, cdn }: CspOptions = {}): string {
  const self = "'self'";
  const d: Record<string, string[]> = {
    "default-src": [self],
    "script-src": [self, "'unsafe-inline'", ...(dev ? ["'unsafe-eval'"] : []), ...(cdn ? [cdn] : []), ...(ads ? ADS_SCRIPT : [])],
    "style-src": [self, "'unsafe-inline'", ...(cdn ? [cdn] : [])],
    "img-src": [self, "data:", "blob:", ...(cdn ? [cdn] : []), ...(ads ? ADS_IMG : [])],
    "font-src": [self, "data:", ...(cdn ? [cdn] : [])],
    "connect-src": [self, ...(dev ? ["ws:", "wss:"] : []), ...(ads ? ADS_CONNECT : [])],
    "frame-src": ads ? ADS_FRAME : ["'none'"],
    "worker-src": [self, "blob:"],
    "manifest-src": [self],
    "object-src": ["'none'"],
    "base-uri": [self],
    "form-action": [self],
    "frame-ancestors": ["'none'"],
  };
  return `${Object.entries(d).map(([k, v]) => `${k} ${v.join(" ")}`).join("; ")}${dev ? "" : "; upgrade-insecure-requests"}`;
}

export function securityHeaders(opts: CspOptions = {}): { key: string; value: string }[] {
  return [
    { key: "Content-Security-Policy", value: contentSecurityPolicy(opts) },
    { key: "X-Content-Type-Options", value: "nosniff" },
    { key: "X-Frame-Options", value: "DENY" },
    { key: "Referrer-Policy", value: "strict-origin-when-cross-origin" },
    { key: "Permissions-Policy", value: "camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=(), browsing-topics=()" },
    { key: "Cross-Origin-Opener-Policy", value: "same-origin" },
    { key: "Cross-Origin-Resource-Policy", value: "same-origin" },
    { key: "X-DNS-Prefetch-Control", value: "off" },
    { key: "X-Permitted-Cross-Domain-Policies", value: "none" },
    ...(opts.dev ? [] : [{ key: "Strict-Transport-Security", value: "max-age=63072000; includeSubDomains; preload" }]),
  ];
}
