import { Badge } from "@/components/ui/badge";
import type { ConsentStatus, ContactStatus } from "@/types/contacts";

export function ConsentBadge({ status, suppressed }: { status: ConsentStatus; suppressed?: boolean }) {
  if (suppressed) return <Badge tone="danger">Suppressed</Badge>;
  if (status === "opted_in") return <Badge tone="success">Opted in</Badge>;
  if (status === "opted_out") return <Badge tone="danger">Opted out</Badge>;
  return <Badge tone="neutral">No consent</Badge>;
}

export function StatusBadge({ status }: { status: ContactStatus }) {
  if (status === "archived") return <Badge tone="neutral">Archived</Badge>;
  if (status === "invalid") return <Badge tone="warn">Invalid</Badge>;
  return null;
}

export function TagChip({ name, color }: { name: string; color: string }) {
  return (
    <span className="inline-flex items-center gap-1 rounded-full border border-line px-2 py-0.5 text-2xs text-ink-soft">
      <span className="h-1.5 w-1.5 rounded-full" style={{ background: color }} aria-hidden />
      {name}
    </span>
  );
}
