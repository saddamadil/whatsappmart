import { Badge } from "@/components/ui/badge";

export function TemplateStatusBadge({ status }: { status: string }) {
  const tone = status === "APPROVED" ? "success" : status === "PENDING" || status === "IN_APPEAL" ? "info" : status === "PAUSED" ? "warn" : status === "DELETED" ? "neutral" : "danger";
  return <Badge tone={tone}>{status.charAt(0) + status.slice(1).toLowerCase().replace("_", " ")}</Badge>;
}

export function QualityBadge({ quality }: { quality: string | null }) {
  if (!quality || quality === "UNKNOWN" || quality === "NA") return <Badge tone="neutral">Quality not rated yet</Badge>;
  const q = quality.toUpperCase();
  return <Badge tone={q === "GREEN" ? "success" : q === "YELLOW" ? "warn" : "danger"}>{q === "GREEN" ? "High quality" : q === "YELLOW" ? "Medium quality" : "Low quality"}</Badge>;
}

export function CategoryBadge({ category }: { category: string }) {
  return <Badge tone={category === "MARKETING" ? "info" : "neutral"}>{category.charAt(0) + category.slice(1).toLowerCase()}</Badge>;
}

export function limitLabel(limit: string | null): string {
  if (!limit) return "Not read yet";
  if (limit === "UNLIMITED") return "Unlimited";
  return `${Number(limit).toLocaleString("en-US")} people / 24h`;
}
