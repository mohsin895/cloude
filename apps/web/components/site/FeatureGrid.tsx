import { Icon, type IconName } from "@nelsis/ui";
import { Tilt3D } from "@nelsis/ui/motion";

export function FeatureGrid({ items, columns = 3 }: { items: { icon: IconName; title: string; body: string }[]; columns?: 2 | 3 | 4 }) {
  const cols = { 2: "md:grid-cols-2", 3: "sm:grid-cols-2 lg:grid-cols-3", 4: "sm:grid-cols-2 lg:grid-cols-4" }[columns];
  return (
    <ul className={`nc-rise grid gap-4 ${cols}`}>
      {items.map((f) => (
        <Tilt3D as="li" key={f.title} max={4} className="rounded-lg"><div className="nc-lift group flex h-full flex-col gap-3 rounded-lg border border-line bg-surface p-5 elevation-sm">
          <span className="inline-flex size-10 items-center justify-center rounded-md bg-primary-soft text-primary-soft-ink transition-transform duration-300 group-hover:-rotate-6 group-hover:scale-110"><Icon name={f.icon} size="lg" /></span>
          <h3 className="type-heading-sm text-ink">{f.title}</h3>
          <p className="type-body-sm text-ink-muted">{f.body}</p>
        </div></Tilt3D>
      ))}
    </ul>
  );
}
