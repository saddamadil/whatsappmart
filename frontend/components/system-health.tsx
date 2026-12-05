"use client";

import { useQuery, useQueryClient } from "@tanstack/react-query";
import { useState } from "react";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import { Panel, PanelHeader } from "@/components/ui/panel";
import { Skeleton } from "@/components/ui/skeleton";
import { api, type Envelope } from "@/lib/api";
import { errorMessage } from "@/lib/errors";
import { cn, formatDateTime } from "@/lib/utils";

interface Check {
  key: string;
  label: string;
  level: "ok" | "warning" | "critical";
  message: string;
}
interface Status {
  checked_at: string | null;
  checks: Check[];
  alerts: { email: boolean; webhook: boolean };
}

const ICON: Record<Check["level"], string> = { ok: "bi-check-circle-fill text-accent", warning: "bi-exclamation-triangle-fill text-warn", critical: "bi-x-octagon-fill text-danger" };

/** Results of the five-minute health checks (system:check), with a button to run them now. */
export function SystemHealth() {
  const qc = useQueryClient();
  const status = useQuery({ queryKey: ["system-status"], queryFn: () => api<Envelope<Status>>("/system/status").then((r) => r.data), refetchInterval: 60000 });
  const [running, setRunning] = useState(false);
  const run = async () => {
    setRunning(true);
    try {
      const r = await api<Envelope<Status>>("/system/check", { method: "POST" });
      qc.setQueryData(["system-status"], r.data);
    } catch (e) {
      toast.error(errorMessage(e));
    } finally {
      setRunning(false);
    }
  };
  const s = status.data;
  const problems = s?.checks.filter((c) => c.level !== "ok").length ?? 0;

  return (
    <Panel>
      <PanelHeader
        title="System health"
        description={
          s?.checked_at
            ? `Checked ${formatDateTime(s.checked_at)}. ${problems ? `${problems} need${problems === 1 ? "s" : ""} attention.` : "Everything is working."}`
            : "Checks run every five minutes once the scheduler is running."
        }
        actions={
          <Button variant="secondary" size="sm" onClick={run} disabled={running}>
            <i className="bi bi-arrow-clockwise" aria-hidden /> {running ? "Checking…" : "Check now"}
          </Button>
        }
      />
      {status.isPending ? (
        <div className="p-4">
          <Skeleton className="h-24" />
        </div>
      ) : !s?.checks.length ? (
        <p className="p-4 text-[13px] text-muted">No results yet. Click Check now.</p>
      ) : (
        <ul className="divide-y divide-line">
          {s.checks.map((c) => (
            <li key={c.key} className="grid grid-cols-[20px_150px_1fr] items-start gap-2 px-4 py-2.5 text-[13px]">
              <i className={cn("bi mt-0.5", ICON[c.level])} aria-label={c.level} />
              <span className="font-medium text-ink">{c.label}</span>
              <span className={cn(c.level === "critical" ? "text-danger" : c.level === "warning" ? "text-warn" : "text-ink-soft")}>{c.message}</span>
            </li>
          ))}
        </ul>
      )}
      {s ? (
        <p className="border-t border-line px-4 py-2.5 text-2xs text-muted">
          {s.alerts.email || s.alerts.webhook
            ? `Alerts go to ${[s.alerts.email ? "email" : null, s.alerts.webhook ? "your chat webhook" : null].filter(Boolean).join(" and ")} when a check starts failing or recovers.`
            : "Alerts are off. Set ALERT_EMAIL or ALERT_WEBHOOK_URL in the server .env to be told when a check starts failing."}
        </p>
      ) : null}
    </Panel>
  );
}
