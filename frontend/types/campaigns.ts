import type { TemplateComponent, TemplateRequirements } from "@/types/whatsapp";

export interface Rule {
  field: string;
  op: string;
  value?: string | number | (string | number)[] | null;
}

export interface RuleGroup {
  match: "all" | "any";
  rules: (Rule | RuleGroup)[];
}

export function isGroup(r: Rule | RuleGroup): r is RuleGroup {
  return (r as RuleGroup).rules !== undefined;
}

export interface SegmentField {
  key: string;
  label: string;
  type: "text" | "group" | "tag" | "enum" | "date" | "number" | "boolean" | "select";
  ops: string[];
  options?: string[] | null;
  custom?: boolean;
}

export interface SegmentFieldsResponse {
  fields: SegmentField[];
  groups: { id: number; name: string }[];
  tags: { id: number; name: string }[];
  suggestions: Record<string, string[]>;
}

export interface Segment {
  id: number;
  name: string;
  description: string | null;
  definition: RuleGroup;
  last_count: number | null;
  last_counted_at: string | null;
  summary: string;
  updated_at: string | null;
  in_use?: boolean;
}

export type SkipReason = "invalid" | "suppressed" | "opted_out" | "no_consent" | "us_marketing_pause" | "missing_variable";

export interface Breakdown {
  total: number;
  eligible: number;
  skipped: Record<string, number>;
  reason_labels: Record<string, string>;
}

export interface SampleContact {
  id: number;
  name: string | null;
  phone: string;
  company?: string | null;
  city?: string | null;
  country: string | null;
  consent?: string;
  skip_reason: string | null;
}

export interface SegmentPreview extends Breakdown {
  sample: SampleContact[];
  description: string;
}

export type CampaignStatus =
  | "DRAFT"
  | "VALIDATING"
  | "READY_FOR_REVIEW"
  | "APPROVED"
  | "QUEUED"
  | "SENDING"
  | "PAUSED"
  | "COMPLETED"
  | "PARTIALLY_COMPLETED"
  | "FAILED"
  | "CANCELLED";

export interface CampaignCounts {
  recipients: number;
  submitted: number;
  delivered: number;
  read: number;
  failed: number;
  skipped: number;
  replies: number;
  opt_outs: number;
}

export interface CampaignSummary {
  id: number;
  name: string;
  description: string | null;
  status: CampaignStatus;
  pause_reason: string | null;
  is_mock: boolean;
  template: { id: number; name: string; language: string; category: string } | null;
  account: { id: number; display_phone: string | null } | null;
  counts: CampaignCounts;
  processed: number;
  progress: number;
  eligible_at_review: number | null;
  created_at: string | null;
  updated_at: string | null;
  started_at: string | null;
  completed_at: string | null;
  cancelled_at: string | null;
  paused_at: string | null;
}

export interface MappingEntry {
  source: "field" | "static";
  field?: string;
  fallback?: string;
  value?: string;
}

export type Mapping = Partial<Record<"header" | "body" | "buttons", Record<string, MappingEntry>>>;

export interface Slot {
  part: "header" | "body" | "buttons";
  key: string;
  label: string;
}

export interface CampaignTemplate {
  id: number;
  whatsapp_account_id: number;
  name: string;
  language: string;
  category: string;
  status: string;
  quality: string | null;
  components: TemplateComponent[];
  requirements: TemplateRequirements;
  slots: Slot[];
}

export interface Audience {
  segment_id: number | null;
  group_ids: number[];
  rules: RuleGroup | null;
}

export interface Review {
  blocking: string[];
  warnings: string[];
  counts: { total: number; eligible: number; skipped: Record<string, number> };
  reason_labels: Record<string, string>;
  account: {
    display_phone: string | null;
    connection_status: string;
    health_status: string;
    quality_rating: string | null;
    messaging_limit: string | null;
    is_coexistence: boolean;
  } | null;
  template: { id: number; name: string; language: string; category: string; status: string } | null;
  capacity: { limit: number | null; used_24h: number; available: number | null; throughput_mps: number; estimated_minutes: number } | null;
  cost: { currency: string; category: string; amount: number | null; priced_contacts: number; unpriced_contacts: number; note: string } | null;
  samples: {
    contact: { id: number; name: string | null; phone: string };
    values: { header?: string[] | Record<string, string>; body?: string[] | Record<string, string>; buttons?: Record<string, string>; header_media?: { link?: string } };
    missing: string[];
    rendered: Record<string, string>;
  }[];
  mock: boolean;
  checked_at: string;
}

export interface CampaignDetail extends CampaignSummary {
  whatsapp_account_id: number | null;
  template_id: number | null;
  template_detail: CampaignTemplate | null;
  audience: Audience;
  variable_mapping: Mapping;
  media: { link?: string; id?: string };
  review: Review | null;
  validated_at: string | null;
  editable: boolean;
  launched: boolean;
  audience_snapshot_at: string | null;
}

export interface CampaignOptions {
  accounts: { id: number; display_phone: string | null; verified_name: string | null }[];
  templates: CampaignTemplate[];
  segments: { id: number; name: string; last_count: number | null }[];
  groups: { id: number; name: string; member_count: number }[];
  sources: { key: string; label: string; custom?: boolean }[];
  exclude_us_marketing: boolean;
}

export interface CampaignReport {
  campaign: CampaignSummary;
  recipients_by_status: Record<string, number>;
  skip_reasons: Record<string, number>;
  reason_labels: Record<string, string>;
  errors: { code: string; message: string | null; count: number }[];
  rates: { delivered: number | null; read: number | null; replied: number | null; opted_out: number | null };
  sent_per_minute: Record<string, number>;
  capacity: { limit: number | null; used_24h: number; available: number | null; waiting_for_capacity: boolean; throughput_mps: number } | null;
}

export interface RecipientRow {
  id: number;
  contact_id: number;
  name: string | null;
  phone_e164: string;
  status: string;
  skip_reason: string | null;
  skip_label: string | null;
  error_code: string | null;
  error_message: string | null;
  attempts: number;
  submitted_at: string | null;
  replied_at: string | null;
  updated_at: string;
}

export type CampaignTab = "all" | "drafts" | "active" | "paused" | "completed" | "failed" | "cancelled";
