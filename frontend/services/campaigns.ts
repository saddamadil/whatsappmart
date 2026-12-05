import { api, type Envelope } from "@/lib/api";
import type {
  Audience,
  Breakdown,
  CampaignDetail,
  CampaignOptions,
  CampaignReport,
  CampaignSummary,
  CampaignTab,
  Mapping,
  RecipientRow,
  Review,
  RuleGroup,
  SampleContact,
  Segment,
  SegmentFieldsResponse,
  SegmentPreview,
} from "@/types/campaigns";

interface PageMeta {
  current_page: number;
  last_page: number;
  total: number;
  per_page: number;
}

export const segmentsService = {
  list: () => api<Envelope<Segment[]>>("/segments").then((r) => r.data),
  get: (id: number) => api<Envelope<Segment>>(`/segments/${id}`).then((r) => r.data),
  fields: () => api<Envelope<SegmentFieldsResponse>>("/segments/fields").then((r) => r.data),
  preview: (definition: RuleGroup, segment_id?: number) =>
    api<Envelope<SegmentPreview>>("/segments/preview", { method: "POST", body: { definition, segment_id } }).then((r) => r.data),
  create: (body: { name: string; description?: string | null; definition: RuleGroup }) =>
    api<Envelope<Segment>>("/segments", { method: "POST", body }).then((r) => r.data),
  update: (id: number, body: { name?: string; description?: string | null; definition?: RuleGroup }) =>
    api<Envelope<Segment>>(`/segments/${id}`, { method: "PATCH", body }).then((r) => r.data),
  remove: (id: number) => api<Envelope<{ deleted: boolean }>>(`/segments/${id}`, { method: "DELETE" }),
};

export interface CampaignUpdate {
  name?: string;
  description?: string | null;
  audience?: Audience;
  template_id?: number | null;
  variable_mapping?: Mapping | null;
  media?: { link?: string; id?: string } | null;
}

export const campaignsService = {
  list: (params: { tab?: CampaignTab; q?: string; page?: number }) =>
    api<{ data: CampaignSummary[]; meta: PageMeta & { tabs: Record<CampaignTab, number> } }>("/campaigns", { params }),
  options: () => api<Envelope<CampaignOptions>>("/campaigns/options").then((r) => r.data),
  get: (id: number) => api<Envelope<CampaignDetail>>(`/campaigns/${id}`).then((r) => r.data),
  create: (body: { name: string; description?: string | null }) => api<Envelope<CampaignDetail>>("/campaigns", { method: "POST", body }).then((r) => r.data),
  update: (id: number, body: CampaignUpdate) => api<Envelope<CampaignDetail>>(`/campaigns/${id}`, { method: "PATCH", body }).then((r) => r.data),
  remove: (id: number) => api<Envelope<{ deleted: boolean }>>(`/campaigns/${id}`, { method: "DELETE" }),
  duplicate: (id: number) => api<Envelope<CampaignDetail>>(`/campaigns/${id}/duplicate`, { method: "POST" }).then((r) => r.data),
  audiencePreview: (id: number, audience: Audience) =>
    api<Envelope<Breakdown & { sample: SampleContact[] }>>(`/campaigns/${id}/audience-preview`, { method: "POST", body: { audience } }).then((r) => r.data),
  review: (id: number) => api<Envelope<{ review: Review; campaign: CampaignDetail }>>(`/campaigns/${id}/preview`, { method: "POST" }).then((r) => r.data),
  launch: (id: number, body: { idempotency_key: string; confirm: boolean; confirmed_count: number }) =>
    api<Envelope<CampaignDetail>>(`/campaigns/${id}/launch`, { method: "POST", body }).then((r) => r.data),
  pause: (id: number) => api<Envelope<CampaignDetail>>(`/campaigns/${id}/pause`, { method: "POST" }).then((r) => r.data),
  resume: (id: number) => api<Envelope<CampaignDetail>>(`/campaigns/${id}/resume`, { method: "POST" }).then((r) => r.data),
  cancel: (id: number) => api<Envelope<CampaignDetail>>(`/campaigns/${id}/cancel`, { method: "POST" }).then((r) => r.data),
  report: (id: number) => api<Envelope<CampaignReport>>(`/campaigns/${id}/report`).then((r) => r.data),
  recipients: (id: number, params: { status?: string; q?: string; page?: number }) =>
    api<{ data: RecipientRow[]; meta: PageMeta }>(`/campaigns/${id}/recipients`, { params }),
};
