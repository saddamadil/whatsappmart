import { api, type Envelope } from "@/lib/api";
import type { TestStatus, WaAccount, WaSettings, WaTemplate, WaTemplateDetail } from "@/types/whatsapp";

export const whatsappService = {
  settings: () => api<Envelope<WaSettings>>("/settings/whatsapp").then((r) => r.data),
  connect: (body: { waba_id: string; phone_number_id: string; access_token: string }) =>
    api<Envelope<WaAccount>>("/settings/whatsapp/connect", { method: "POST", body }).then((r) => r.data),
  refresh: (id: number) => api<Envelope<WaAccount>>(`/settings/whatsapp/${id}/refresh`, { method: "POST" }).then((r) => r.data),
  update: (id: number, body: { throughput_mps: number }) => api<Envelope<WaAccount>>(`/settings/whatsapp/${id}`, { method: "PATCH", body }).then((r) => r.data),
  replaceToken: (id: number, access_token: string) =>
    api<Envelope<WaAccount>>(`/settings/whatsapp/${id}/token`, { method: "POST", body: { access_token } }).then((r) => r.data),
  disconnect: (id: number) => api<Envelope<WaAccount>>(`/settings/whatsapp/${id}`, { method: "DELETE" }).then((r) => r.data),
  sendTest: (body: { whatsapp_account_id: number; template_id: number; to: string; region?: string; values: Record<string, unknown> }) =>
    api<Envelope<{ message_id: number; whatsapp_message_id: string; transport: "live" | "mock"; status: string }>>("/settings/whatsapp/test", {
      method: "POST",
      body,
    }).then((r) => r.data),
  testStatus: (messageId: number) => api<Envelope<TestStatus>>(`/settings/whatsapp/test/${messageId}`).then((r) => r.data),
};

export const templatesService = {
  list: (params: { status?: string; category?: string; q?: string; whatsapp_account_id?: number }) =>
    api<Envelope<WaTemplate[]>>("/templates", { params }).then((r) => r.data),
  get: (id: number) => api<Envelope<WaTemplateDetail>>(`/templates/${id}`).then((r) => r.data),
  sync: () => api<Envelope<{ account: string; synced?: number; error?: string }[]>>("/templates/sync", { method: "POST" }).then((r) => r.data),
};
