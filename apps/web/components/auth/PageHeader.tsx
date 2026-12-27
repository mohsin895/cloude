export function PageHeader({ title, description, action }: { title: string; description?: React.ReactNode; action?: React.ReactNode }) {
  return (
    <div className="mb-8 flex flex-wrap items-end justify-between gap-4">
      <div>
        <h1 className="type-heading-lg text-ink">{title}</h1>
        {description ? <p className="type-body-md mt-1 max-w-[60ch] text-ink-muted">{description}</p> : null}
      </div>
      {action}
    </div>
  );
}

export function Section({ title, description, children, action }: { title: string; description?: React.ReactNode; children: React.ReactNode; action?: React.ReactNode }) {
  return (
    <section className="mb-8 rounded-xl border border-line bg-surface p-5 sm:p-6" aria-labelledby={`h-${title.replace(/\W+/g, "-").toLowerCase()}`}>
      <div className="mb-4 flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 id={`h-${title.replace(/\W+/g, "-").toLowerCase()}`} className="type-heading-sm text-ink">{title}</h2>
          {description ? <p className="type-body-sm mt-1 max-w-[65ch] text-ink-muted">{description}</p> : null}
        </div>
        {action}
      </div>
      {children}
    </section>
  );
}
