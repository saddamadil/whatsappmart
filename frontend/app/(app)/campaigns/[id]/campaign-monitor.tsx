"use client";

import { keepPreviousData, useQuery, useQueryClient } from "@tanstack/react-query";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { useState } from "react";
import { toast } from "sonner";
import { ACTIVE, CampaignStatusBadge, ProgressBar } from "@/components/campaigns/status";
import { Button } from "@/components/ui/button";
import { ConfirmDialog } from "@/components/ui/confirm";
import { Select } from "@/components/ui/field";
import { Pagination } from "@/components/ui/pagination";
import { PasswordExportDialog } from "@/components/ui/password-export";
import { Panel, PanelHeader } from "@/components/ui/panel";
import { Skeleton } from "@/components/ui/skeleton";
import { EmptyRow, Table, Td, Th } from "@/components/ui/table";
import { errorMessage } from "@/lib/errors";
import { cn, formatDateTime, formatNumber } from "@/lib/utils";
import { campaignsService } from "@/services/campaigns";
import { reportsService } from "@/services/inbox";
import type { CampaignDetail } from "@/types/campaigns";

const RECIPIENT_STATUS: Record<string, string> = {
  pending: "Waiting",
  queued: "Queued",
  sending: "Sending",
  submitted: "Sent",
  delivered: "Delivered",
  read: "Read",
  failed: "Failed",
  skipped: "Left out",
  cancelled: "Cancelled",
};

export function CampaignMonitor({ campaign }: { campaign: CampaignDetail }) {
  const qc = useQueryClient();
  const router = useRouter();
  const live = ACTIVE.includes(campaign.status);
  const report = useQuery({
    queryKey: ["campaign-report", campaign.id],
    queryFn: () => campaignsService.report(campaign.id),
    refetchInterval: live ? 3000 : false,
  });
  const [confirm, setConfirm] = useState<"pause" | "cancel" | null>(null);
  const [busy, setBusy] = useState(false);
  const [exporting, setExporting] = useState(false);

  const act = async (fn: () => Promise<CampaignDetail>, done: string) => {
    setBusy(true);
    try {
      const c = await fn();
      qc.setQueryData(["campaign", campaign.id], c);
      qc.invalidateQueries({ queryKey: ["campaign-report", campaign.id] });
      qc.invalidateQueries({ queryKey: ["campaigns"] });
      toast.success(done);
    } catch (e) {
      toast.error(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  const c = campaign.counts;
  const r = report.data;
  const canPause = ["QUEUED", "SENDING"].includes(campaign.status);
  const canCancel = !["COMPLETED", "PARTIALLY_COMPLETED", "FAILED", "CANCELLED"].includes(campaign.status);

  return (
    <div className="space-y-4">
      <Panel>
        <div className="flex flex-wrap items-start justify-between gap-3 px-4 py-3">
          <div className="min-w-0">
            <div className="flex flex-wrap items-center gap-2">
              <h2 className="text-[15px] font-semibold text-ink">{campaign.name}</h2>
              <CampaignStatusBadge status={campaign.status} />
              {campaign.is_mock ? <span className="text-2xs font-medium text-warn">Mock run: nothing reached WhatsApp</span> : null}
            </div>
            <p className="mt-0.5 text-[13px] text-muted">
              {campaign.template ? `${campaign.template.name} (${campaign.template.language})` : ""}
              {campaign.account?.display_phone ? ` from ${campaign.account.display_phone}` : ""}
              {campaign.started_at ? `. Started ${formatDateTime(campaign.started_at)}` : ""}
              {campaign.completed_at ? `, finished ${formatDateTime(campaign.completed_at)}` : ""}
              {campaign.cancelled_at ? `, cancelled ${formatDateTime(campaign.cancelled_at)}` : ""}
            </p>
          </div>
          <div className="flex flex-wrap gap-2">
            {canPause ? (
              <Button variant="secondary" size="sm" disabled={busy} onClick={() => setConfirm("pause")}>
                <i className="bi bi-pause-fill" aria-hidden /> Pause
              </Button>
            ) : null}
            {campaign.status === "PAUSED" ? (
              <Button size="sm" disabled={busy} onClick={() => act(() => campaignsService.resume(campaign.id), "Sending resumed.")}>
                <i className="bi bi-play-fill" aria-hidden /> Resume
              </Button>
            ) : null}
            {canCancel ? (
              <Button variant="ghost" size="sm" disabled={busy} onClick={() => setConfirm("cancel")}>
                Cancel campaign
              </Button>
            ) : null}
            <Button variant="ghost" size="sm" onClick={() => setExporting(true)}>
              <i className="bi bi-download" aria-hidden /> Export
            </Button>
            <Button
              variant="ghost"
              size="sm"
              disabled={busy}
              onClick={async () => {
                try {
                  const copy = await campaignsService.duplicate(campaign.id);
                  router.push(`/campaigns/${copy.id}`);
                } catch (e) {
                  toast.error(errorMessage(e));
                }
              }}
            >
              <i className="bi bi-copy" aria-hidden /> Duplicate
            </Button>
          </div>
        </div>
        {campaign.pause_reason ? (
          <p className="border-t border-line bg-warn-soft px-4 py-2.5 text-[13px] text-warn">
            <i className="bi bi-exclamation-triangle mr-1.5" aria-hidden />
            {campaign.pause_reason}
          </p>
        ) : null}
        {r?.capacity?.waiting_for_capacity ? (
          <p className="border-t border-line bg-info-soft px-4 py-2.5 text-[13px] text-info">
            <i className="bi bi-hourglass-split mr-1.5" aria-hidden />
            Meta&apos;s 24-hour limit for this number is used up ({formatNumber(r.capacity.used_24h)} of {formatNumber(r.capacity.limit)} people). The remaining messages wait and go out
            automatically as capacity frees up over the next 24 hours.
          </p>
        ) : null}
        <div className="space-y-2 border-t border-line px-4 py-4">
          <div className="flex items-baseline justify-between gap-3 text-[13px]">
            <span className="text-ink-soft">
              {campaign.status === "QUEUED"
                ? "Preparing the audience snapshot…"
                : `${formatNumber(campaign.processed)} of ${formatNumber(c.recipients)} processed${live && r?.capacity ? `, up to ${formatNumber(r.capacity.throughput_mps)} per second` : ""}`}
            </span>
            <span className="tabular font-medium text-ink">{Math.round(campaign.progress)}%</span>
          </div>
          <ProgressBar value={campaign.progress} tone={campaign.status === "PAUSED" ? "warn" : "accent"} className="h-2" />
        </div>
        <dl className="grid grid-cols-2 border-t border-line sm:grid-cols-4 lg:grid-cols-8">
          <Stat label="Recipients" value={c.recipients} />
          <Stat label="Sent" value={c.submitted} />
          <Stat label="Delivered" value={c.delivered} rate={r?.rates.delivered} />
          <Stat label="Read" value={c.read} rate={r?.rates.read} />
          <Stat label="Replies" value={c.replies} rate={r?.rates.replied} />
          <Stat label="Failed" value={c.failed} tone={c.failed ? "danger" : undefined} />
          <Stat label="Left out" value={c.skipped} />
          <Stat label="Opt-outs" value={c.opt_outs} rate={r?.rates.opted_out} tone={c.opt_outs ? "warn" : undefined} />
        </dl>
      </Panel>

      <div className="grid gap-4 lg:grid-cols-2">
        <Panel>
          <PanelHeader title="Left out" description="Not sent, by reason. Consent and suppression were checked at launch and again before each message." />
          <div className="p-4">
            {!r ? (
              <Skeleton className="h-16" />
            ) : Object.keys(r.skip_reasons).length === 0 ? (
              <p className="text-[13px] text-muted">Nobody was left out.</p>
            ) : (
              <dl className="space-y-1 text-[13px]">
                {Object.entries(r.skip_reasons).map(([k, n]) => (
                  <div key={k} className="flex justify-between gap-3">
                    <dt className="text-ink-soft">{r.reason_labels[k] ?? k}</dt>
                    <dd className="tabular text-muted">{formatNumber(n)}</dd>
                  </div>
                ))}
              </dl>
            )}
          </div>
        </Panel>
        <Panel>
          <PanelHeader title="Errors" description="Messages Meta refused, most common first." />
          <div className="p-4">
            {!r ? (
              <Skeleton className="h-16" />
            ) : r.errors.length === 0 ? (
              <p className="text-[13px] text-muted">No errors.</p>
            ) : (
              <ul className="space-y-2 text-[13px]">
                {r.errors.map((e) => (
                  <li key={e.code} className="flex justify-between gap-3">
                    <span className="text-ink-soft">
                      <span className="font-medium text-ink">{e.code}</span> {e.message}
                    </span>
                    <span className="tabular shrink-0 text-muted">{formatNumber(e.count)}</span>
                  </li>
                ))}
              </ul>
            )}
          </div>
        </Panel>
      </div>

      <Recipients campaignId={campaign.id} live={live} />

      <ConfirmDialog
        open={confirm === "pause"}
        onOpenChange={(o) => !o && setConfirm(null)}
        tone="primary"
        title="Pause sending?"
        body="Messages already handed to Meta still arrive and report their status. The rest wait until you resume."
        confirmLabel="Pause"
        onConfirm={() => act(() => campaignsService.pause(campaign.id), "Campaign paused.")}
      />
      <ConfirmDialog
        open={confirm === "cancel"}
        onOpenChange={(o) => !o && setConfirm(null)}
        title="Cancel this campaign?"
        body={`No new messages will be sent. The ${formatNumber(c.submitted)} already sent keep receiving delivery and read updates. This can't be undone; duplicate the campaign to send again.`}
        confirmLabel="Cancel campaign"
        onConfirm={() => act(() => campaignsService.cancel(campaign.id), "Campaign cancelled.")}
      />
      <PasswordExportDialog
        open={exporting}
        onOpenChange={setExporting}
        title="Export recipients"
        description={`Every recipient of "${campaign.name}" with status, timestamps and errors, as CSV. The file contains phone numbers; exports are recorded in the audit log.`}
        url={reportsService.campaignExportUrl(campaign.id)}
      />
      <p className="text-2xs text-muted">
        Delivery, read and reply counts keep updating after sending finishes, as Meta reports them.{" "}
        <Link href="/contacts" className="text-accent hover:underline">
          Contacts
        </Link>{" "}
        who opted out are suppressed automatically.
      </p>
    </div>
  );
}

function Stat({ label, value, rate, tone }: { label: string; value: number; rate?: number | null; tone?: "danger" | "warn" }) {
  return (
    <div className="border-b border-r border-line px-4 py-3 last:border-r-0">
      <dt className="text-2xs text-muted">{label}</dt>
      <dd className={cn("tabular text-lg font-semibold", tone === "danger" ? "text-danger" : tone === "warn" ? "text-warn" : "text-ink")}>
        {formatNumber(value)}
        {rate !== undefined && rate !== null ? <span className="ml-1.5 text-2xs font-normal text-muted">{rate}%</span> : null}
      </dd>
    </div>
  );
}

function Recipients({ campaignId, live }: { campaignId: number; live: boolean }) {
  const [status, setStatus] = useState("");
  const [page, setPage] = useState(1);
  const list = useQuery({
    queryKey: ["campaign-recipients", campaignId, status, page],
    queryFn: () => campaignsService.recipients(campaignId, { status: status || undefined, page }),
    placeholderData: keepPreviousData,
    refetchInterval: live ? 5000 : false,
  });

  return (
    <Panel className="overflow-hidden">
      <PanelHeader
        title="Recipients"
        actions={
          <Select
            aria-label="Filter by status"
            value={status}
            onChange={(e) => {
              setStatus(e.target.value);
              setPage(1);
            }}
            className="h-8 w-40 py-0 text-[13px]"
          >
            <option value="">All statuses</option>
            {Object.entries(RECIPIENT_STATUS).map(([k, v]) => (
              <option key={k} value={k}>
                {v}
              </option>
            ))}
          </Select>
        }
      />
      <Table>
        <thead>
          <tr>
            <Th>Contact</Th>
            <Th>Status</Th>
            <Th className="hidden md:table-cell">Detail</Th>
            <Th className="hidden lg:table-cell">Sent</Th>
          </tr>
        </thead>
        <tbody>
          {list.isPending ? (
            <tr>
              <Td colSpan={4}>
                <Skeleton className="h-5" />
              </Td>
            </tr>
          ) : !list.data?.data.length ? (
            <EmptyRow colSpan={4}>No recipients here.</EmptyRow>
          ) : (
            list.data.data.map((r) => (
              <tr key={r.id}>
                <Td>
                  <Link href={`/contacts/${r.contact_id}`} className="font-medium text-ink hover:text-accent">
                    {r.name || r.phone_e164}
                  </Link>
                  {r.name ? <p className="tabular text-2xs text-muted">{r.phone_e164}</p> : null}
                </Td>
                <Td className="text-[13px]">
                  <span className={cn(r.status === "failed" && "text-danger", ["delivered", "read"].includes(r.status) && "text-accent")}>{RECIPIENT_STATUS[r.status] ?? r.status}</span>
                  {r.replied_at ? <span className="ml-1.5 text-2xs text-info">replied</span> : null}
                </Td>
                <Td className="hidden max-w-md text-[13px] text-muted md:table-cell">
                  <span className="line-clamp-2">{r.skip_label ?? r.error_message ?? ""}</span>
                </Td>
                <Td className="hidden whitespace-nowrap text-[13px] lg:table-cell">{formatDateTime(r.submitted_at)}</Td>
              </tr>
            ))
          )}
        </tbody>
      </Table>
      {list.data && list.data.meta.last_page > 1 ? (
        <Pagination page={list.data.meta.current_page} lastPage={list.data.meta.last_page} total={list.data.meta.total} perPage={list.data.meta.per_page} onPage={setPage} />
      ) : null}
    </Panel>
  );
}
