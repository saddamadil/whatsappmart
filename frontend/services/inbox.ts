import { api, type Envelope } from "@/lib/api";
import type { ConversationRow, MessageDetail, MessageRow, ReportOverview, Thread, CampaignReportRow } from "@/types/inbox";

interface PageMeta {
  current_page: number;
  last_page: number;
  total: number;
  per_page: number;
}

export const inboxService = {
  list: (params: { status?: string; unread?: string; q?: string; page?: number }) =>
    api<{ data: ConversationRow[]; meta: PageMeta & { counts: { open: number; closed: number; unread: number } } }>("/conversations", { params }),
  thread: (id: number) => api<Envelope<Thread>>(`/conversations/${id}`).then((r) => r.data),
  replyText: (id: number, text: string) => api<Envelope<{ id: number }>>(`/conversations/${id}/reply`, { method: "POST", body: { text } }),
  replyTemplate: (id: number, template_id: number, values: Record<string, unknown>) =>
    api<Envelope<{ id: number }>>(`/conversations/${id}/reply`, { method: "POST", body: { template_id, values } }),
  setStatus: (id: number, status: "open" | "closed") => api(`/conversations/${id}`, { method: "PATCH", body: { status } }),
};

export type MessageFilters = { direction?: string; purpose?: string; status?: string; transport?: string; q?: string; from?: string; to?: string; campaign_id?: string };

function qs(params: Record<string, string | undefined>) {
  const s = new URLSearchParams(Object.entries(params).filter(([, v]) => v) as [string, string][]).toString();
  return s ? `?${s}` : "";
}

export const reportsService = {
  overview: (params: { from?: string; to?: string; include_mock?: string }) => api<Envelope<ReportOverview>>("/reports/overview", { params }).then((r) => r.data),
  exportUrl: (params: { from?: string; to?: string; include_mock?: string }) => `/api/v1/reports/export${qs(params)}`,
  campaignPerformance: () => api<Envelope<CampaignReportRow[]>>("/dashboard/campaign-performance").then((r) => r.data),
  messages: (params: MessageFilters & { page?: number }) => api<{ data: MessageRow[]; meta: PageMeta & { total_capped?: boolean } }>("/messages", { params }),
  message: (id: number) => api<Envelope<MessageDetail>>(`/messages/${id}`).then((r) => r.data),
  messagesExportUrl: (params: MessageFilters) => `/api/v1/messages/export${qs(params)}`,
  campaignExportUrl: (id: number) => `/api/v1/campaigns/${id}/export`,
};
