import { Badge } from "@/components/ui/badge";
import type { ImportStatus } from "@/types/contacts";

const MAP: Record<ImportStatus, [string, "neutral" | "info" | "success" | "danger" | "warn"]> = {
  uploaded: ["Waiting for column matching", "neutral"],
  mapped: ["Waiting to start", "neutral"],
  queued: ["Queued", "info"],
  processing: ["Importing", "info"],
  completed: ["Completed", "success"],
  failed: ["Stopped with an error", "danger"],
  cancelled: ["Cancelled", "warn"],
};

export function ImportStatusBadge({ status }: { status: ImportStatus }) {
  const [label, tone] = MAP[status];
  return <Badge tone={tone}>{label}</Badge>;
}
