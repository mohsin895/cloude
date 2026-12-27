import * as React from "react";
import { cn } from "@nelsis/ui";
import { Reveal, SplitText } from "@nelsis/ui/motion";

export function Section({ id, className, children, tone = "default", labelledBy }: { id?: string; className?: string; children: React.ReactNode; tone?: "default" | "subtle" | "deep"; labelledBy?: string }) {
  return (
    <section
      id={id}
      aria-labelledby={labelledBy}
      className={cn(
        "relative py-16 md:py-24",
        "nc-section",
        tone === "subtle" && "bg-canvas-subtle",
        tone === "deep" && "overflow-hidden bg-navy-950 text-ink",
        className
      )}
      data-theme={tone === "deep" ? "dark" : undefined}
    >
      {tone === "deep" ? <div className="nc-aurora" aria-hidden="true"><i /></div> : <div className="nc-dots pointer-events-none absolute inset-0" aria-hidden="true" />}
      <div className="relative mx-auto max-w-[1200px] px-4">{children}</div>
    </section>
  );
}

export function SectionHeader({ id, eyebrow, title, lead, align = "left", action }: { id?: string; eyebrow?: string; title: React.ReactNode; lead?: React.ReactNode; align?: "left" | "center"; action?: React.ReactNode }) {
  return (
    <Reveal amount={0.2} className={cn("mb-10 flex flex-col gap-4 md:mb-12", align === "center" ? "items-center text-center" : "md:flex-row md:items-end md:justify-between")}>
      <div className={cn("flex max-w-[680px] flex-col gap-3", align === "center" && "items-center")}>
        {eyebrow ? <span className="nc-eyebrow type-overline text-primary">{eyebrow}</span> : null}
        <h2 id={id} className="type-heading-xl md:type-display-lg text-ink">{typeof title === "string" ? <SplitText text={title} /> : title}</h2>
        {lead ? <p className="type-body-lg text-ink-muted">{lead}</p> : null}
      </div>
      {action ? <div className="shrink-0">{action}</div> : null}
    </Reveal>
  );
}
