"use client";

import { useQuery, useQueryClient } from "@tanstack/react-query";
import Link from "next/link";
import { useParams } from "next/navigation";
import { useState } from "react";
import { toast } from "sonner";
import { ImportStatusBadge } from "@/components/contacts/import-status";
import { Button } from "@/components/ui/button";
import { ConfirmDialog } from "@/components/ui/confirm";
import { Panel, PanelHeader } from "@/components/ui/panel";
import { Skeleton } from "@/components/ui/skeleton";
import { errorMessage } from "@/lib/errors";
import { formatDateTime, formatNumber } from "@/lib/utils";
import { importsService } from "@/services/contacts";

const RUNNING = ["queued", "processing"];

export function ImportProgress() {
  const { id } = useParams<{ id: string }>();
  const importId = Number(id);
  const qc = useQueryClient();
  const [cancelling, setCancelling] = useState(false);
  const q = useQuery({
    queryKey: ["import", importId],
    queryFn: () => importsService.status(importId),
    refetchInterval: (query) => (query.state.data && RUNNING.includes(query.state.data.status) ? 1500 : false),
  });

  if (q.isPending) return <Skeleton className="h-48 w-full" />;
  if (q.isError) return <Panel className="p-5 text-sm">{errorMessage(q.error)}</Panel>;
  const i = q.data;
  const pct = i.total_rows ? Math.min(100, Math.round((i.processed_rows / i.total_rows) * 100)) : 0;
  const running = RUNNING.includes(i.status);

  const resume = async () => {
    try {
      qc.setQueryData(["import", importId], await importsService.resume(importId));
      toast.success("Import resumed from where it stopped.");
    } catch (e) {
      toast.error(errorMessage(e));
    }
  };

  return (
    <div className="space-y-4">
      <Link href="/contacts/imports" className="text-[13px] text-muted hover:text-ink">
        <i className="bi bi-arrow-left" aria-hidden /> Imports
      </Link>
      <Panel>
        <PanelHeader title={i.file_name} description={`Started ${formatDateTime(i.started_at ?? i.created_at)}${i.completed_at ? `, finished ${formatDateTime(i.completed_at)}` : ""}`} actions={<ImportStatusBadge status={i.status} />} />
        <div className="space-y-5 p-4">
          <div>
            <div className="flex items-baseline justify-between text-sm">
              <span className="text-ink-soft">{running ? (i.total_rows ? "Importing rows" : "Counting rows") : "Rows read"}</span>
              <span className="tabular">
                <span className="text-lg font-semibold text-ink">{formatNumber(i.processed_rows)}</span> of {formatNumber(i.total_rows)} ({pct}%)
              </span>
            </div>
            <div className="mt-2 h-2.5 overflow-hidden rounded-full bg-canvas ring-1 ring-line" role="progressbar" aria-valuemin={0} aria-valuemax={100} aria-valuenow={pct} aria-label="Import progress">
              <div className="h-full rounded-full bg-accent transition-[width] duration-500" style={{ width: `${pct}%` }} />
            </div>
            {running ? <p className="mt-2 text-[13px] text-muted">You can leave this page. The import keeps running on the server.</p> : null}
          </div>

          <dl className="grid grid-cols-2 gap-px overflow-hidden rounded-md border border-line bg-line sm:grid-cols-4">
            <Stat label="New contacts" value={i.created_count} />
            <Stat label="Duplicates" value={i.duplicate_count} hint={i.updated_count ? `${formatNumber(i.updated_count)} existing contacts updated` : "Repeated in the file or already saved"} />
            <Stat label="Invalid numbers" value={i.invalid_count} danger={i.invalid_count > 0} />
            <Stat label="Duplicate rule" text={{ skip: "Left as they are", update_empty: "Filled missing details", update_all: "Overwrote with file" }[i.options?.duplicate_policy ?? "skip"]} />
          </dl>

          {i.status === "failed" ? (
            <div className="rounded-md bg-danger-soft px-3 py-2 text-[13px] text-danger">
              The import stopped: {i.error_message}. Everything up to row {formatNumber(i.processed_rows)} is saved. Resuming continues from there without duplicates.
            </div>
          ) : null}

          <div className="flex flex-wrap gap-2">
            {i.has_report ? (
              <Button variant="secondary" asChild>
                <a href={importsService.reportUrl(i.id)}>
                  <i className="bi bi-file-earmark-arrow-down" aria-hidden /> Download row report
                </a>
              </Button>
            ) : null}
            {i.status === "completed" ? (
              <Button asChild>
                <Link href={`/contacts?import_id=${i.id}&status=all`}>View imported contacts</Link>
              </Button>
            ) : null}
            {i.status === "failed" ? <Button onClick={resume}>Resume import</Button> : null}
            {running ? (
              <Button variant="ghost" onClick={() => setCancelling(true)}>
                Cancel import
              </Button>
            ) : null}
          </div>
          {i.has_report ? <p className="text-2xs text-muted">The report lists every invalid number, duplicate and skipped value with its line in your file.</p> : null}
        </div>
      </Panel>
      <ConfirmDialog
        open={cancelling}
        onOpenChange={setCancelling}
        title="Cancel this import?"
        body="Rows already imported stay in your contacts. The rest of the file is not imported."
        confirmLabel="Cancel import"
        onConfirm={async () => qc.setQueryData(["import", importId], await importsService.cancel(importId))}
      />
    </div>
  );
}

function Stat({ label, value, text, hint, danger }: { label: string; value?: number; text?: string; hint?: string; danger?: boolean }) {
  return (
    <div className="bg-surface px-3 py-2.5">
      <dt className="text-[13px] text-muted">{label}</dt>
      <dd className={`tabular font-semibold ${text ? "text-sm" : "text-lg"} ${danger ? "text-danger" : "text-ink"}`}>{text ?? formatNumber(value)}</dd>
      {hint ? <dd className="text-2xs text-muted">{hint}</dd> : null}
    </div>
  );
}
