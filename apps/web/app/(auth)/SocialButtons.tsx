import { backend } from "@/lib/auth/backend";

/** Social sign-in buttons for the providers Laravel has configured (none are shown when none are set up). */
export async function SocialButtons({ next, label = "Continue with" }: { next?: string; label?: string }) {
  const r = await backend<{ id: string; name: string }[]>("/auth/social/providers");
  const providers = r.ok ? r.data : [];
  if (providers.length === 0) return null;
  return (
    <div className="mt-6">
      <div className="relative my-4 text-center">
        <span className="type-body-sm relative z-10 bg-surface px-3 text-ink-subtle">or</span>
        <span className="absolute inset-x-0 top-1/2 h-px bg-line" aria-hidden="true" />
      </div>
      <div className="flex flex-col gap-2">
        {providers.map((p) => (
          <a key={p.id} href={`/auth/social/${p.id}/start${next ? `?next=${encodeURIComponent(next)}` : ""}`}
            className="type-label inline-flex h-10 items-center justify-center rounded-md border border-line-strong bg-surface text-ink hover:bg-surface-sunken">
            {label} {p.name}
          </a>
        ))}
      </div>
    </div>
  );
}
