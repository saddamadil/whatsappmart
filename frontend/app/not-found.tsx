import Link from "next/link";

export default function NotFound() {
  return (
    <main className="grid min-h-dvh place-items-center p-6 text-center">
      <div>
        <p className="text-sm font-semibold text-ink">This page doesn&apos;t exist.</p>
        <Link href="/dashboard" className="mt-3 inline-block text-sm font-medium text-accent hover:underline">
          Go to the dashboard
        </Link>
      </div>
    </main>
  );
}
