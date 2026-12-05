"use client";

import { keepPreviousData, useQuery } from "@tanstack/react-query";
import Link from "next/link";
import { useState } from "react";
import { CampaignStatusBadge } from "@/components/campaigns/status";
import { DailyChart } from "@/components/reports/daily-chart";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Panel, PanelHeader } from "@/components/ui/panel";
import { Segmented } from "@/components/ui/segmented";
import { Skeleton } from "@/components/ui/skeleton";
import { EmptyRow, Table, Td, Th } from "@/components/ui/table";
import { errorMessage } from "@/lib/errors";
import { cn, formatDateTime, formatNumber } from "@/lib/utils";
import { reportsService } from "@/services/inbox";
import type { CampaignStatus } from "@/types/campaigns";

const PRESETS = [
  { value: 7, label: "7 days" },
  { value: 30, label: "30 days" },
  { value: 90, label: "90 days" },
  { value: 0, label: "Custom" },
];

function iso(d: Date) {
  return d.toISOString().slice(0, 10);
}

function pct(v: number | null) {
  return v === null ? "–" : `${v}%`;
}

export function ReportsView() {
  const [preset, setPreset] = useState(30);
  const today = new Date();
  const [custom, setCustom] = useState({ from: iso(new Date(today.getTime() - 29 * 864e5)), to: iso(today) });
  const [includeMock, setIncludeMock] = useState(false);
  const range = preset ? { from: iso(new Date(today.getTime() - (preset - 1) * 864e5)), to: iso(today) } : custom;
  const params = { ...range, include_mock: includeMock ? "1" : undefined };

  const report = useQuery({ queryKey: ["report", params], queryFn: () => reportsService.overview(params), placeholderData: keepPreviousData });
  const r = report.data;

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="flex flex-wrap items-center gap-2">
          <Segmented label="Date range" value={preset} options={PRESETS} onChange={setPreset} />
          {preset === 0 ? (
            <span className="flex items-center gap-1.5 text-[13px] text-muted">
              <Input type="date" aria-label="From" value={custom.from} max={custom.to} onChange={(e) => setCustom({ ...custom, from: e.target.value })} className="h-8 w-36" />
              to
              <Input type="date" aria-label="To" value={custom.to} min={custom.from} onChange={(e) => setCustom({ ...custom, to: e.target.value })} className="h-8 w-36" />
            </span>
          ) : null}
          {r && (r.mock_campaigns > 0 || includeMock) ? (
            <label className="flex items-center gap-1.5 text-[13px] text-ink-soft">
              <input type="checkbox" className="size-4 accent-[var(--color-accent)]" checked={includeMock} onChange={(e) => setIncludeMock(e.target.checked)} />
              Include mock runs ({formatNumber(r.mock_campaigns)})
            </label>
          ) : null}
        </div>
        <Button variant="secondary" size="sm" asChild>
          <a href={reportsService.exportUrl(params)}>
            <i className="bi bi-download" aria-hidden /> Export CSV
          </a>
        </Button>
      </div>

      {report.isError ? (
        <Panel className="p-5 text-sm text-danger">{errorMessage(report.error)}</Panel>
      ) : !r ? (
        <Skeleton className="h-96" />
      ) : (
        <div className={cn("space-y-4", report.isFetching && "opacity-70")}>
          {includeMock ? (
            <p className="rounded-[var(--radius-control)] border border-warn/30 bg-warn-soft px-4 py-2.5 text-[13px] text-warn">Mock runs are included: these numbers contain messages that never reached WhatsApp.</p>
          ) : null}
          <Panel>
            <dl className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6">
              <Kpi label="Sent (accepted by Meta)" value={formatNumber(r.totals.submitted)} hint={r.totals.not_sent ? `${formatNumber(r.totals.not_sent)} refused before sending` : undefined} />
              <Kpi label="Delivered" value={pct(r.rates.delivered)} hint={`${formatNumber(r.totals.delivered)} messages`} />
              <Kpi label="Read" value={pct(r.rates.read)} hint={`${formatNumber(r.totals.read)} messages`} />
              <Kpi label="Failed" value={pct(r.rates.failed)} hint={`${formatNumber(r.totals.failed)} after sending`} tone={r.totals.failed ? "danger" : undefined} />
              <Kpi label="Customer replies" value={formatNumber(r.totals.replies)} />
              <Kpi label="Opt-outs" value={formatNumber(r.totals.opt_outs)} tone={r.totals.opt_outs ? "warn" : undefined} />
            </dl>
          </Panel>

          <Panel>
            <PanelHeader title="Campaign messages per day" description="Delivered and read are counted on the day the message was sent." />
            <div className="p-4">{r.totals.submitted || r.totals.replies ? <DailyChart data={r.daily} /> : <p className="py-10 text-center text-[13px] text-muted">No campaign messages in this period.</p>}</div>
          </Panel>

          <Panel className="overflow-hidden">
            <PanelHeader title="Campaign comparison" description="Rates use messages Meta accepted. Failed is the share of all recipients." />
            <Table>
              <thead>
                <tr>
                  <Th>Campaign</Th>
                  <Th className="text-right">Sent</Th>
                  <Th className="text-right">Delivered</Th>
                  <Th className="text-right">Read</Th>
                  <Th className="text-right">Failed</Th>
                  <Th className="text-right">Replies</Th>
                  <Th className="text-right">Opt-outs</Th>
                </tr>
              </thead>
              <tbody>
                {!r.campaigns.length ? (
                  <EmptyRow colSpan={7}>No campaigns started in this period.</EmptyRow>
                ) : (
                  r.campaigns.map((c) => (
                    <tr key={c.id} className="hover:bg-canvas/70">
                      <Td>
                        <Link href={`/campaigns/${c.id}`} className="font-medium text-ink hover:text-accent">
                          {c.name}
                        </Link>
                        <div className="mt-0.5 flex flex-wrap items-center gap-1.5 text-2xs text-muted">
                          <CampaignStatusBadge status={c.status as CampaignStatus} />
                          {c.template}
                          <span>{formatDateTime(c.started_at)}</span>
                          {c.is_mock ? <span className="text-warn">mock</span> : null}
                        </div>
                      </Td>
                      <Td className="tabular text-right">{formatNumber(c.submitted)}</Td>
                      <Rate value={c.delivered_rate} n={c.delivered} />
                      <Rate value={c.read_rate} n={c.read} />
                      <Rate value={c.failed_rate} n={c.failed} danger />
                      <Rate value={c.reply_rate} n={c.replies} />
                      <Rate value={c.opt_out_rate} n={c.opt_outs} />
                    </tr>
                  ))
                )}
              </tbody>
            </Table>
          </Panel>

          <Panel>
            <PanelHeader title="Why messages failed" description="Error codes Meta returned for campaign messages, most common first." />
            <div className="p-4">
              {!r.failures.length ? (
                <p className="text-[13px] text-muted">No failed messages in this period.</p>
              ) : (
                <ul className="space-y-2 text-[13px]">
                  {r.failures.map((f) => (
                    <li key={f.code} className="flex justify-between gap-3">
                      <span className="text-ink-soft">
                        <span className="font-medium text-ink">{f.code}</span> {f.message}
                      </span>
                      <span className="tabular shrink-0 text-muted">{formatNumber(f.count)}</span>
                    </li>
                  ))}
                </ul>
              )}
            </div>
          </Panel>
        </div>
      )}
    </div>
  );
}

function Kpi({ label, value, hint, tone }: { label: string; value: string; hint?: string; tone?: "danger" | "warn" }) {
  return (
    <div className="border-b border-r border-line px-4 py-3">
      <dt className="text-2xs text-muted">{label}</dt>
      <dd className={cn("tabular text-xl font-semibold", tone === "danger" ? "text-danger" : tone === "warn" ? "text-warn" : "text-ink")}>{value}</dd>
      {hint ? <dd className="text-2xs text-muted">{hint}</dd> : null}
    </div>
  );
}

function Rate({ value, n, danger }: { value: number | null; n: number; danger?: boolean }) {
  return (
    <Td className="tabular text-right">
      <span className={cn(danger && n > 0 ? "text-danger" : "text-ink")}>{pct(value)}</span>
      <span className="block text-2xs text-muted">{formatNumber(n)}</span>
    </Td>
  );
}
