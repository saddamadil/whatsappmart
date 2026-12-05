"use client";

import { useQuery } from "@tanstack/react-query";
import Link from "next/link";
import { useState } from "react";
import { Badge } from "@/components/ui/badge";
import { Panel, PanelHeader } from "@/components/ui/panel";
import { Segmented } from "@/components/ui/segmented";
import { Skeleton } from "@/components/ui/skeleton";
import { useDashboardStats } from "@/hooks/use-dashboard";
import { cn, formatNumber, percent } from "@/lib/utils";
import { reportsService } from "@/services/inbox";
import type { CapacityRow, DashboardStats } from "@/types/api";

const RANGES = [
  { value: 1, label: "24h" },
  { value: 7, label: "7 days" },
  { value: 30, label: "30 days" },
  { value: 90, label: "90 days" },
];

export function DashboardView() {
  const [days, setDays] = useState(30);
  const { data, isPending, isError, error, refetch, isFetching } = useDashboardStats(days);

  if (isError) {
    return (
      <Panel className="p-5">
        <p className="font-semibold">Couldn&apos;t load the dashboard.</p>
        <p className="mt-1 text-sm text-muted">{error.message}</p>
        <button className="mt-3 text-sm font-medium text-accent hover:underline" onClick={() => refetch()}>
          Try again
        </button>
      </Panel>
    );
  }

  return (
    <div className="space-y-5">
      <CapacityPanel rows={data?.messaging_capacity} loading={isPending} />

      {data ? <SetupChecklist stats={data} /> : null}

      <Panel>
        <PanelHeader
          title="Activity"
          description={isFetching && !isPending ? "Updating…" : "Counts come straight from stored contacts, messages and opt-outs."}
          actions={<Segmented label="Time range" value={days} options={RANGES} onChange={setDays} />}
        />
        {isPending || !data ? <ActivitySkeleton /> : <Activity stats={data} />}
      </Panel>

      <RecentCampaigns />
    </div>
  );
}

function CapacityPanel({ rows, loading }: { rows?: CapacityRow[]; loading: boolean }) {
  return (
    <Panel>
      <PanelHeader title="Sending capacity" description="Unique people you can start conversations with in the last rolling 24 hours, against your live Meta limit." />
      <div className="p-4">
        {loading ? (
          <Skeleton className="h-16 w-full" />
        ) : !rows || rows.length === 0 ? (
          <div className="flex flex-wrap items-center justify-between gap-3">
            <p className="text-sm text-ink-soft">
              No WhatsApp number is connected yet. Capacity appears here once a number is connected and its Meta limit is read.
            </p>
            <Link href="/whatsapp" className="text-sm font-medium text-accent hover:underline">
              WhatsApp connection
            </Link>
          </div>
        ) : (
          <ul className="space-y-5">
            {rows.map((r) => (
              <CapacityMeter key={r.whatsapp_account_id} row={r} />
            ))}
          </ul>
        )}
      </div>
    </Panel>
  );
}

function CapacityMeter({ row }: { row: CapacityRow }) {
  const unlimited = row.messaging_limit === "UNLIMITED";
  const limit = unlimited ? null : Number(row.messaging_limit ?? 0);
  const ratio = limit ? Math.min(1, row.used_24h / limit) : 0;
  const tone = ratio >= 0.9 ? "bg-danger" : ratio >= 0.7 ? "bg-warn" : "bg-accent";
  const quality = row.quality_rating?.toUpperCase();

  return (
    <li>
      <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
        <div className="flex items-center gap-2">
          <span className="text-sm font-medium">{row.display_phone ?? `Account ${row.whatsapp_account_id}`}</span>
          {quality ? (
            <Badge tone={quality === "GREEN" ? "success" : quality === "YELLOW" ? "warn" : quality === "RED" ? "danger" : "neutral"}>
              Quality {quality.toLowerCase()}
            </Badge>
          ) : null}
        </div>
        <p className="tabular text-sm text-muted">
          <span className="text-2xl font-semibold tracking-tight text-ink">{formatNumber(row.used_24h)}</span>
          {" of "}
          {unlimited ? "unlimited" : limit ? formatNumber(limit) : "limit not read yet"}
          {row.remaining_24h !== null && limit ? ` · ${formatNumber(row.remaining_24h)} left` : null}
        </p>
      </div>
      {limit ? (
        <div className="mt-2 h-2.5 overflow-hidden rounded-full bg-canvas ring-1 ring-line" role="meter" aria-valuemin={0} aria-valuemax={limit} aria-valuenow={row.used_24h} aria-label="Recipients used in the last 24 hours">
          <div className={cn("h-full rounded-full transition-[width]", tone)} style={{ width: `${Math.max(ratio * 100, row.used_24h ? 1 : 0)}%` }} />
        </div>
      ) : null}
    </li>
  );
}

function Activity({ stats }: { stats: DashboardStats }) {
  const s = stats;
  return (
    <div className="grid divide-y divide-line md:grid-cols-[1fr_1.4fr_1fr] md:divide-x md:divide-y-0">
      <Column title="Audience">
        <Figure label="Contacts" value={s.total_contacts} />
        <Figure label="Opted in and sendable" value={s.valid_opted_in_contacts} hint={s.total_contacts ? `${percent(s.valid_opted_in_contacts, s.total_contacts)} of contacts` : undefined} />
        <Figure label="Opt-outs" value={s.opt_outs} hint={`in the last ${rangeText(s.range_days)}`} />
      </Column>

      <Column title="Delivery">
        <FunnelRow label="Submitted to WhatsApp" value={s.messages_submitted} base={s.messages_submitted} />
        <FunnelRow label="Delivered" value={s.messages_delivered} base={s.messages_submitted} />
        <FunnelRow label="Read" value={s.messages_read} base={s.messages_submitted} />
        <FunnelRow label="Failed" value={s.messages_failed} base={s.messages_submitted} danger />
      </Column>

      <Column title="Engagement">
        <Figure label="Campaigns sending or paused" value={s.active_campaigns} />
        <Figure label="Customer replies" value={s.customer_replies} hint={`in the last ${rangeText(s.range_days)}`} />
      </Column>
    </div>
  );
}

function rangeText(days: number) {
  return days === 1 ? "24 hours" : `${days} days`;
}

function Column({ title, children }: { title: string; children: React.ReactNode }) {
  return (
    <div className="p-4">
      <h3 className="mb-3 text-[13px] font-medium text-muted">{title}</h3>
      <div className="space-y-4">{children}</div>
    </div>
  );
}

function Figure({ label, value, hint }: { label: string; value: number; hint?: string }) {
  return (
    <div>
      <p className="text-[13px] text-ink-soft">{label}</p>
      <p className="tabular text-xl font-semibold tracking-tight">{formatNumber(value)}</p>
      {hint ? <p className="text-2xs text-muted">{hint}</p> : null}
    </div>
  );
}

function FunnelRow({ label, value, base, danger }: { label: string; value: number; base: number; danger?: boolean }) {
  const w = base ? (value / base) * 100 : 0;
  return (
    <div>
      <div className="flex items-baseline justify-between gap-2">
        <span className="text-[13px] text-ink-soft">{label}</span>
        <span className="tabular text-sm">
          <span className="font-semibold">{formatNumber(value)}</span>
          <span className="ml-2 inline-block w-12 text-right text-muted">{label.startsWith("Submitted") ? "" : percent(value, base)}</span>
        </span>
      </div>
      <div className="mt-1 h-1.5 rounded-full bg-canvas">
        <div className={cn("h-full rounded-full", danger ? "bg-danger/70" : "bg-ink/70")} style={{ width: `${w}%` }} />
      </div>
    </div>
  );
}

function ActivitySkeleton() {
  return (
    <div className="grid gap-4 p-4 md:grid-cols-3">
      {[0, 1, 2].map((i) => (
        <div key={i} className="space-y-3">
          <Skeleton className="h-4 w-24" />
          <Skeleton className="h-8 w-32" />
          <Skeleton className="h-8 w-28" />
        </div>
      ))}
    </div>
  );
}

function SetupChecklist({ stats }: { stats: DashboardStats }) {
  const steps = [
    { done: true, label: "Administrator account created", href: "/settings" },
    { done: stats.messaging_capacity.length > 0, label: "Connect your WhatsApp Business number", href: "/whatsapp" },
    { done: stats.total_contacts > 0, label: "Import contacts with their consent records", href: "/contacts" },
    { done: stats.messages_submitted > 0, label: "Review and launch your first campaign", href: "/campaigns" },
  ];
  if (steps.every((s) => s.done)) return null;
  const doneCount = steps.filter((s) => s.done).length;

  return (
    <Panel>
      <PanelHeader title="Set up" description={`${doneCount} of ${steps.length} done. These steps follow the order the engine needs them.`} />
      <ol className="divide-y divide-line">
        {steps.map((s, i) => (
          <li key={s.label}>
            <Link href={s.href} className="flex items-center gap-3 px-4 py-2.5 text-sm hover:bg-canvas">
              <span
                className={cn(
                  "grid h-6 w-6 shrink-0 place-items-center rounded-full text-2xs font-semibold",
                  s.done ? "bg-accent text-white" : "border border-line-strong text-muted",
                )}
                aria-hidden
              >
                {s.done ? <i className="bi bi-check-lg" /> : i + 1}
              </span>
              <span className={cn("flex-1", s.done ? "text-muted line-through decoration-line-strong" : "text-ink")}>{s.label}</span>
              <span className="sr-only">{s.done ? "Done" : "To do"}</span>
              <i className="bi bi-chevron-right text-xs text-muted" aria-hidden />
            </Link>
          </li>
        ))}
      </ol>
    </Panel>
  );
}

function RecentCampaigns() {
  const q = useQuery({ queryKey: ["campaign-performance"], queryFn: reportsService.campaignPerformance, refetchInterval: 30000 });
  const pct = (v: number | null) => (v === null ? "–" : `${v}%`);
  return (
    <Panel className="overflow-hidden">
      <PanelHeader
        title="Recent campaigns"
        description="The last five launched campaigns. Rates use messages Meta accepted."
        actions={
          <Link href="/reports" className="text-[13px] font-medium text-accent hover:underline">
            All reports
          </Link>
        }
      />
      {q.isPending ? (
        <div className="p-4">
          <Skeleton className="h-16" />
        </div>
      ) : !q.data?.length ? (
        <p className="p-4 text-[13px] text-muted">
          No campaigns sent yet.{" "}
          <Link href="/campaigns" className="font-medium text-accent hover:underline">
            Create a campaign
          </Link>
        </p>
      ) : (
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="border-b border-line text-left text-2xs text-muted">
                <th className="px-4 py-2 font-medium">Campaign</th>
                <th className="px-4 py-2 text-right font-medium">Sent</th>
                <th className="px-4 py-2 text-right font-medium">Delivered</th>
                <th className="px-4 py-2 text-right font-medium">Read</th>
                <th className="px-4 py-2 text-right font-medium">Replies</th>
                <th className="px-4 py-2 text-right font-medium">Opt-outs</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-line">
              {q.data.map((c) => (
                <tr key={c.id}>
                  <td className="px-4 py-2">
                    <Link href={`/campaigns/${c.id}`} className="font-medium text-ink hover:text-accent">
                      {c.name}
                    </Link>
                  </td>
                  <td className="tabular px-4 py-2 text-right">{formatNumber(c.submitted)}</td>
                  <td className="tabular px-4 py-2 text-right">{pct(c.delivered_rate)}</td>
                  <td className="tabular px-4 py-2 text-right">{pct(c.read_rate)}</td>
                  <td className="tabular px-4 py-2 text-right">{formatNumber(c.replies)}</td>
                  <td className="tabular px-4 py-2 text-right">{formatNumber(c.opt_outs)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </Panel>
  );
}
