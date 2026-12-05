import { api, ApiError, type Envelope } from "@/lib/api";
import type {
  Contact,
  ContactDetail,
  ContactFilters,
  ContactImport,
  CustomField,
  DuplicatePolicy,
  Facets,
  Group,
  Paginated,
  Suppression,
  Tag,
} from "@/types/contacts";

type Params = Record<string, string | number | undefined>;

export const contactsService = {
  list: (params: ContactFilters & { page?: number; per_page?: number; sort?: string }) =>
    api<Paginated<Contact>>("/contacts", { params: params as Params }),
  facets: () => api<Envelope<Facets>>("/contacts/facets").then((r) => r.data),
  get: (id: number) => api<Envelope<ContactDetail>>(`/contacts/${id}`).then((r) => r.data),
  create: (body: Record<string, unknown>) => api<Envelope<ContactDetail>>("/contacts", { method: "POST", body }).then((r) => r.data),
  update: (id: number, body: Record<string, unknown>) =>
    api<Envelope<ContactDetail>>(`/contacts/${id}`, { method: "PATCH", body }).then((r) => r.data),
  archive: (id: number) => api<Envelope<ContactDetail>>(`/contacts/${id}`, { method: "DELETE" }).then((r) => r.data),
  destroy: (id: number) => api<Envelope<{ deleted: boolean }>>(`/contacts/${id}`, { method: "DELETE", params: { permanent: 1 } }),
  recordConsent: (id: number, body: { status: "opted_in" | "opted_out"; source: string; text?: string; evidence?: string; captured_at?: string }) =>
    api(`/contacts/${id}/consents`, { method: "POST", body }),
  bulk: (body: {
    action: string;
    ids?: number[];
    all_matching?: boolean;
    filters?: ContactFilters;
    group_id?: number;
    tag_ids?: number[];
  }) => api<Envelope<{ affected: number }>>("/contacts/bulk", { method: "POST", body }).then((r) => r.data),
  confirmPassword: (password: string) => api("/auth/confirm-password", { method: "POST", body: { password } }),
  exportUrl: (filters: ContactFilters) => {
    const qs = new URLSearchParams(Object.entries(filters).filter(([, v]) => v) as [string, string][]).toString();
    return `/api/v1/contacts/export${qs ? `?${qs}` : ""}`;
  },
};

export const groupsService = {
  list: () => api<Envelope<Group[]>>("/groups").then((r) => r.data),
  create: (body: { name: string; description?: string | null }) => api<Envelope<Group>>("/groups", { method: "POST", body }).then((r) => r.data),
  update: (id: number, body: { name?: string; description?: string | null }) =>
    api<Envelope<Group>>(`/groups/${id}`, { method: "PATCH", body }).then((r) => r.data),
  remove: (id: number) => api(`/groups/${id}`, { method: "DELETE" }),
};

export const tagsService = {
  list: () => api<Envelope<Tag[]>>("/tags").then((r) => r.data),
  create: (body: { name: string; color?: string }) => api<Envelope<Tag>>("/tags", { method: "POST", body }).then((r) => r.data),
  update: (id: number, body: { name?: string; color?: string }) => api(`/tags/${id}`, { method: "PATCH", body }),
  remove: (id: number) => api(`/tags/${id}`, { method: "DELETE" }),
};

export const customFieldsService = {
  list: () => api<Envelope<CustomField[]>>("/custom-fields").then((r) => r.data),
  create: (body: { field_key: string; field_label: string; field_type: string; options?: string[] }) =>
    api<Envelope<CustomField>>("/custom-fields", { method: "POST", body }).then((r) => r.data),
  update: (id: number, body: { field_label?: string; options?: string[] }) => api(`/custom-fields/${id}`, { method: "PATCH", body }),
  remove: (id: number) => api(`/custom-fields/${id}`, { method: "DELETE" }),
};

export const suppressionService = {
  list: (params: { q?: string; reason?: string; page?: number }) => api<Paginated<Suppression>>("/suppressions", { params }),
  add: (body: { phone: string; region?: string; reason: string; source?: string }) => api("/suppressions", { method: "POST", body }),
  remove: (id: number) => api(`/suppressions/${id}`, { method: "DELETE" }),
};

/** Multipart upload; the shared api() helper only sends JSON. */
async function uploadFile(file: File): Promise<ContactImport> {
  const read = () => document.cookie.split("; ").find((c) => c.startsWith("XSRF-TOKEN="))?.slice(11);
  if (!read()) await fetch("/sanctum/csrf-cookie", { credentials: "include" });
  const form = new FormData();
  form.append("file", file);
  const res = await fetch("/api/v1/contacts/import", {
    method: "POST",
    body: form,
    credentials: "include",
    headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest", "X-XSRF-TOKEN": decodeURIComponent(read() ?? "") },
  });
  const json = await res.json().catch(() => ({}));
  if (!res.ok) throw new ApiError(res.status, json.errors?.file?.[0] ?? json.message ?? "Upload failed.", json.errors ?? {});
  return json.data;
}

export const importsService = {
  list: () => api<Envelope<ContactImport[]>>("/contacts/imports").then((r) => r.data),
  upload: uploadFile,
  get: (id: number) => api<Envelope<ContactImport>>(`/contacts/import/${id}`).then((r) => r.data),
  start: (
    id: number,
    body: { mapping: string[]; default_country: string; duplicate_policy: DuplicatePolicy; group_id?: number | null; tag_ids?: number[]; source?: string },
  ) => api<Envelope<ContactImport>>(`/contacts/import/${id}/start`, { method: "POST", body }).then((r) => r.data),
  status: (id: number) => api<Envelope<ContactImport>>(`/contacts/import/${id}/status`).then((r) => r.data),
  resume: (id: number) => api<Envelope<ContactImport>>(`/contacts/import/${id}/resume`, { method: "POST" }).then((r) => r.data),
  cancel: (id: number) => api<Envelope<ContactImport>>(`/contacts/import/${id}/cancel`, { method: "POST" }).then((r) => r.data),
  reportUrl: (id: number) => `/api/v1/contacts/import/${id}/report`,
};
