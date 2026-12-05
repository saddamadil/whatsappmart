export type ContactStatus = "active" | "invalid" | "archived";
export type ConsentStatus = "unknown" | "opted_in" | "opted_out";

export interface TagRef {
  id: number;
  name: string;
  color: string;
}

export interface Contact {
  id: number;
  phone: string;
  name: string | null;
  email: string | null;
  company: string | null;
  industry: string | null;
  product_interest: string | null;
  city: string | null;
  state: string | null;
  country: string | null;
  source: string | null;
  status: ContactStatus;
  consent_status: ConsentStatus;
  suppressed: boolean;
  last_interaction_at: string | null;
  created_at: string;
  updated_at: string;
  tags?: TagRef[];
  groups?: { id: number; name: string }[];
}

export interface ConsentRecord {
  id: number;
  status: "opted_in" | "opted_out";
  source: string;
  text: string | null;
  evidence: string | null;
  captured_at: string;
  revoked_at: string | null;
}

export interface ContactDetail extends Contact {
  custom_fields: Record<string, string>;
  suppression: { reason: string; source: string | null; suppressed_at: string } | null;
  consents: ConsentRecord[];
  import_id: number | null;
}

export interface Paginated<T> {
  data: T[];
  meta: { current_page: number; last_page: number; per_page: number; total: number };
}

export interface Group {
  id: number;
  name: string;
  description: string | null;
  member_count: number;
  created_at: string;
}

export interface Tag extends TagRef {
  contact_count: number;
}

export type CustomFieldType = "text" | "number" | "date" | "boolean" | "select";

export interface CustomField {
  id: number;
  field_key: string;
  field_label: string;
  field_type: CustomFieldType;
  options: string[];
}

export interface Suppression {
  id: number;
  phone: string;
  reason: string;
  source: string | null;
  suppressed_at: string;
  contact_id: number | null;
}

export type ImportStatus = "uploaded" | "mapped" | "queued" | "processing" | "completed" | "failed" | "cancelled";

export interface ImportPreview {
  headers: string[];
  sample: string[][];
  suggested_mapping: string[];
}

export interface ContactImport {
  id: number;
  file_name: string;
  file_type: "csv" | "xlsx";
  status: ImportStatus;
  total_rows: number;
  processed_rows: number;
  created_count: number;
  updated_count: number;
  duplicate_count: number;
  invalid_count: number;
  has_report: boolean;
  options: { default_country: string; duplicate_policy: DuplicatePolicy; group_id: number | null; tag_ids: number[]; source: string } | null;
  error_message: string | null;
  created_at: string;
  started_at: string | null;
  completed_at: string | null;
  preview?: ImportPreview;
}

export type DuplicatePolicy = "skip" | "update_empty" | "update_all";

export interface ContactFilters {
  q?: string;
  status?: string;
  consent?: string;
  country?: string;
  source?: string;
  group_id?: string;
  tag_id?: string;
  suppressed?: string;
  import_id?: string;
}

export interface Facets {
  countries: { value: string; count: number }[];
  sources: { value: string; count: number }[];
}
