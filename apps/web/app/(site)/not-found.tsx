import Link from "next/link";
import { buttonVariants } from "@nelsis/ui";
import { Illustration } from "@/components/site/Illustration";

export default function NotFound() {
  return (
    <section className="mx-auto flex max-w-[640px] flex-col items-center gap-5 px-4 py-20 text-center">
      <Illustration kind="transfer" className="w-full max-w-[360px]" />
      <h1 className="type-heading-xl text-ink">We couldn&apos;t find that page</h1>
      <p className="type-body-lg text-ink-muted">It may have moved. Try one of these instead.</p>
      <div className="flex flex-wrap justify-center gap-3">
        <Link href="/" className={buttonVariants({})}>Home</Link>
        <Link href="/pricing" className={buttonVariants({ variant: "secondary" })}>Pricing</Link>
        <Link href="/knowledge-base" className={buttonVariants({ variant: "secondary" })}>Knowledge base</Link>
      </div>
    </section>
  );
}
