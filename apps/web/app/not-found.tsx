import Link from "next/link";

export default function RootNotFound() {
  return (
    <main id="main" className="mx-auto flex min-h-dvh max-w-[560px] flex-col items-center justify-center gap-4 px-4 text-center">
      <h1 className="type-heading-xl text-ink">Page not found</h1>
      <Link href="/" className="text-primary underline underline-offset-4">Go to the home page</Link>
    </main>
  );
}
