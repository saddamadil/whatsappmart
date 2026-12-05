import { Badge } from "@/components/ui/badge";
import { cn } from "@/lib/utils";
import type { CampaignStatus } from "@/types/campaigns";

const STATUS: Record<CampaignStatus, { label: string; tone: "neutral" | "success" | "warn" | "danger" | "info" }> = {
  DRAFT: { label: "Draft", tone: "neutral" },
  VALIDATING: { label: "Checking", tone: "neutral" },
  READY_FOR_REVIEW: { label: "Ready to launch", tone: "info" },
  APPROVED: { label: "Approved", tone: "info" },
  QUEUED: { label: "Preparing", tone: "info" },
  SENDING: { label: "Sending", tone: "success" },
  PAUSED: { label: "Paused", tone: "warn" },
  COMPLETED: { label: "Completed", tone: "success" },
  PARTIALLY_COMPLETED: { label: "Completed with failures", tone: "warn" },
  FAILED: { label: "Failed", tone: "danger" },
  CANCELLED: { label: "Cancelled", tone: "neutral" },
};

export function statusLabel(s: CampaignStatus) {
  return STATUS[s]?.label ?? s;
}

export function CampaignStatusBadge({ status }: { status: CampaignStatus }) {
  const s = STATUS[status] ?? { label: status, tone: "neutral" as const };
  return (
    <Badge tone={s.tone}>
      {status === "SENDING" ? <span className="size-1.5 animate-pulse rounded-full bg-current" aria-hidden /> : null}
      {s.label}
    </Badge>
  );
}

export function ProgressBar({ value, className, tone = "accent" }: { value: number; className?: string; tone?: "accent" | "warn" }) {
  return (
    <div
      className={cn("h-1.5 overflow-hidden rounded-full bg-canvas ring-1 ring-line", className)}
      role="progressbar"
      aria-valuemin={0}
      aria-valuemax={100}
      aria-valuenow={Math.round(value)}
    >
      <div className={cn("h-full transition-[width] duration-500", tone === "warn" ? "bg-warn" : "bg-accent")} style={{ width: `${Math.min(100, value)}%` }} />
    </div>
  );
}

export const ACTIVE: CampaignStatus[] = ["APPROVED", "QUEUED", "SENDING"];
