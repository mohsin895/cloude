"use client";
import { Button } from "@nelsis/ui";

export default function ErrorPage({ reset }: { error: Error; reset: () => void }) {
  return (
    <section role="alert" className="mx-auto flex max-w-[560px] flex-col items-center gap-4 px-4 py-24 text-center">
      <h1 className="type-heading-xl text-ink">Something went wrong on our side</h1>
      <p className="type-body-lg text-ink-muted">Please try again. If it keeps happening, contact support and tell us which page you were on.</p>
      <Button onClick={reset}>Try again</Button>
    </section>
  );
}
