export interface WaAccount {
  id: number;
  waba_id: string;
  phone_number_id: string;
  display_phone: string | null;
  verified_name: string | null;
  business_name: string | null;
  connection_status: "pending" | "connected" | "disconnected" | "error";
  number_status: string | null;
  name_status: string | null;
  platform_type: string | null;
  quality_rating: string | null;
  messaging_limit: string | null;
  throughput_level: string | null;
  throughput_cap: number;
  throughput_mps: number;
  is_coexistence: boolean;
  health_status: "unknown" | "available" | "limited" | "blocked";
  health_issues: { entity_type: string | null; can_send_message: string | null; errors: string[] }[];
  account_review_status: string | null;
  token: { expires_at: string | null; never_expires: boolean; scopes: string[]; validated_at: string | null } | null;
  templates: { approved: number; pending: number; rejected: number; total: number };
  webhooks_subscribed_at: string | null;
  templates_synced_at: string | null;
  last_health_check_at: string | null;
  last_error: string | null;
}

export interface WaSettings {
  mode: "live" | "mock";
  graph_version: string | null;
  configuration: { app_id: boolean; app_secret: boolean; verify_token: boolean; graph_version: boolean };
  webhook_url: string;
  verify_token: string | null;
  webhook_fields: string[];
  accounts: WaAccount[];
}

export interface TemplateRequirements {
  format: "POSITIONAL" | "NAMED";
  header: "TEXT" | "IMAGE" | "VIDEO" | "DOCUMENT" | "LOCATION" | null;
  header_variables: string[];
  body_variables: string[];
  buttons: { index: number; type: "url" | "copy_code"; text: string }[];
}

export interface WaTemplate {
  id: number;
  whatsapp_account_id: number;
  name: string;
  language: string;
  category: "MARKETING" | "UTILITY" | "AUTHENTICATION";
  status: string;
  quality: string | null;
  parameter_format: string | null;
  rejected_reason: string | null;
  body_excerpt: string;
  requirements: TemplateRequirements;
  last_synced_at: string | null;
}

export interface TemplateComponent {
  type: "HEADER" | "BODY" | "FOOTER" | "BUTTONS";
  format?: string;
  text?: string;
  buttons?: { type: string; text: string; url?: string; phone_number?: string }[];
}

export interface WaTemplateDetail extends WaTemplate {
  components: TemplateComponent[];
  preview: Record<string, string>;
}

export interface TestStatus {
  status: string;
  transport: "live" | "mock";
  error_code: string | null;
  error_message: string | null;
  sent_at: string | null;
  delivered_at: string | null;
  read_at: string | null;
}
