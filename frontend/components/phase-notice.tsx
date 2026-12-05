import Link from "next/link";
import { Panel } from "@/components/ui/panel";

/**
 * Shown on screens whose feature is scheduled for a later build phase.
 * It states plainly that the screen is not built yet; it never imitates a working feature.
 */
export function PhaseNotice({ phase, summary, plans }: { phase: number; summary: string; plans: string[] }) {
  return (
    <Panel className="max-w-2xl p-5">
      <p className="text-sm font-semibold text-ink">Not built yet. This screen is part of build phase {phase}.</p>
      <p className="mt-1 text-sm text-muted">{summary}</p>
      <p className="mt-4 text-[13px] font-medium text-ink-soft">What it will do</p>
      <ul className="mt-1.5 space-y-1 text-sm text-ink-soft">
        {plans.map((p) => (
          <li key={p} className="flex gap-2">
            <i className="bi bi-dot text-muted" aria-hidden />
            <span>{p}</span>
          </li>
        ))}
      </ul>
      <Link href="/dashboard" className="mt-5 inline-block text-sm font-medium text-accent hover:underline">
        Back to dashboard
      </Link>
    </Panel>
  );
}
