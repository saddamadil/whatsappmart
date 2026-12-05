import type { SampleContact } from "@/types/campaigns";

/** First matching contacts, marked when they will be left out and why. */
export function SampleTable({ rows, labels }: { rows: SampleContact[]; labels: Record<string, string> }) {
  if (!rows.length) return <p className="text-[13px] text-muted">No contacts match.</p>;
  return (
    <div>
      <p className="mb-1.5 text-2xs font-semibold text-muted">First {rows.length} matching</p>
      <ul className="divide-y divide-line rounded-[var(--radius-control)] border border-line text-[13px]">
        {rows.map((c) => (
          <li key={c.id} className="flex items-center justify-between gap-2 px-2.5 py-1.5">
            <span className="min-w-0">
              <span className="block truncate text-ink">{c.name || "No name"}</span>
              <span className="tabular block text-2xs text-muted">{c.phone}</span>
            </span>
            {c.skip_reason ? (
              <span className="shrink-0 text-right text-2xs text-warn">{labels[c.skip_reason] ?? c.skip_reason}</span>
            ) : (
              <i className="bi bi-check2 text-accent" aria-label="Can receive" />
            )}
          </li>
        ))}
      </ul>
    </div>
  );
}
