import Link from "next/link";
import { buttonVariants, cn } from "@nelsis/ui";

export function CtaBand({ title, lead, primary, secondary }: { title: string; lead: string; primary: { label: string; href: string }; secondary?: { label: string; href: string } }) {
  return (
    <section className="px-4 py-16 md:py-24" aria-labelledby="cta-title">
      <div data-theme="dark" className="relative mx-auto max-w-[1200px] overflow-hidden rounded-2xl bg-navy-950 px-6 py-14 text-center md:px-12">
        <div className="nc-aurora" aria-hidden="true"><i /></div>
        <div className="nc-gridlines absolute inset-0" aria-hidden="true" />
        <div className="absolute inset-x-0 -bottom-40 mx-auto h-80 w-[80%] rounded-full opacity-50 blur-3xl" style={{ background: "radial-gradient(closest-side, var(--accent), transparent)" }} aria-hidden="true" />
        <div className="relative mx-auto flex max-w-[640px] flex-col items-center gap-5">
          <h2 id="cta-title" className="type-heading-xl md:type-display-lg text-ink">{title}</h2>
          <p className="type-body-lg text-ink-muted">{lead}</p>
          <div className="flex flex-wrap justify-center gap-3">
            <Link href={primary.href} className={cn(buttonVariants({ size: "lg" }))}>{primary.label}</Link>
            {secondary ? <Link href={secondary.href} className={cn(buttonVariants({ size: "lg", variant: "glass" }))}>{secondary.label}</Link> : null}
          </div>
        </div>
      </div>
    </section>
  );
}
