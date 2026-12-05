import { Skeleton } from "@/components/ui/skeleton";
import { cn, formatNumber } from "@/lib/utils";

/** Who can receive, and why the rest are left out. Eligibility is decided by the server, never by a rule. */
export function AudienceBreakdown({
  data,
  loading,
  className,
}: {
  data?: { total: number; eligible: number; skipped: Record<string, number>; reason_labels: Record<string, string> } | null;
  loading?: boolean;
  className?: string;
}) {
  if (loading && !data) return <Skeleton className={cn("h-28", className)} />;
  if (!data) return null;
  const reasons = Object.entries(data.skipped).filter(([, n]) => n > 0);
  const share = data.total ? Math.round((data.eligible / data.total) * 100) : 0;

  return (
    <div className={cn("space-y-3", loading && "opacity-60", className)} aria-live="polite">
      <div>
        <p className="tabular text-2xl font-semibold text-ink">{formatNumber(data.eligible)}</p>
        <p className="text-[13px] text-muted">
          can receive it, of {formatNumber(data.total)} matching contact{data.total === 1 ? "" : "s"}
        </p>
      </div>
      <div className="h-1.5 overflow-hidden rounded-full bg-canvas ring-1 ring-line" aria-hidden>
        <div className="h-full bg-accent" style={{ width: `${share}%` }} />
      </div>
      {reasons.length ? (
        <dl className="space-y-1 text-[13px]">
          {reasons.map(([k, n]) => (
            <div key={k} className="flex justify-between gap-3">
              <dt className="text-ink-soft">{data.reason_labels[k] ?? k}</dt>
              <dd className="tabular text-muted">{formatNumber(n)} left out</dd>
            </div>
          ))}
        </dl>
      ) : data.total ? (
        <p className="text-[13px] text-muted">Everyone matching is opted in and not suppressed.</p>
      ) : null}
    </div>
  );
}
