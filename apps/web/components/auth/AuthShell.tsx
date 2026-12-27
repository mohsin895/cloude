import Link from "next/link";
import { BrandLogo } from "@/components/site/BrandLogo";

/** Centered layout for sign-in, registration and recovery pages. */
export function AuthShell({ title, subtitle, children, footer, wide = false }: { title: string; subtitle?: React.ReactNode; children: React.ReactNode; footer?: React.ReactNode; wide?: boolean }) {
  return (
    <div className="flex min-h-dvh flex-col bg-canvas-subtle">
      <header className="mx-auto flex h-16 w-full max-w-[1200px] items-center px-4">
        <Link href="/" aria-label="NELSIS CLOUD home"><BrandLogo size="sm" /></Link>
      </header>
      <main id="main" className="flex flex-1 items-start justify-center px-4 pb-16 pt-6 sm:pt-12">
        <div className={wide ? "w-full max-w-[560px]" : "w-full max-w-[420px]"}>
          <div className="rounded-xl border border-line bg-surface p-6 elevation-sm sm:p-8">
            <h1 className="type-heading-lg text-ink">{title}</h1>
            {subtitle ? <p className="type-body-md mt-1.5 text-ink-muted">{subtitle}</p> : null}
            <div className="mt-6">{children}</div>
          </div>
          {footer ? <div className="type-body-sm mt-5 text-center text-ink-muted">{footer}</div> : null}
        </div>
      </main>
    </div>
  );
}
