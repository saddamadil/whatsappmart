export interface ConversationRow {
  id: number;
  status: "open" | "closed";
  unread_count: number;
  window_open: boolean;
  last_message_at: string | null;
  last_message: string;
  last_direction: "inbound" | "outbound" | null;
  contact: { id: number; name: string | null; phone: string; consent: string };
}

export interface ThreadMessage {
  key: string;
  kind: "inbox" | "campaign" | "test";
  direction: "inbound" | "outbound";
  type: string;
  content: string | null;
  media: { template?: string | null; campaign?: string | null; campaign_id?: number | null; mock?: boolean; language?: string; url?: string; caption?: string } | null;
  status: string | null;
  error: string | null;
  at: string;
}

export interface Thread {
  id: number;
  status: "open" | "closed";
  window_open: boolean;
  window_closes_at: string | null;
  last_inbound_at: string | null;
  whatsapp_account_id: number;
  contact: { id: number; name: string | null; phone: string; company: string | null; city: string | null; country: string | null; consent: string; suppressed: boolean };
  messages: ThreadMessage[];
  has_older: boolean;
}

export interface MessageRow {
  id: number;
  direction: "inbound" | "outbound";
  type: string;
  purpose: "campaign" | "test" | "inbox";
  transport: "live" | "mock";
  status: string;
  error_code: string | null;
  error_message: string | null;
  created_at: string;
  sent_at: string | null;
  delivered_at: string | null;
  read_at: string | null;
  failed_at: string | null;
  campaign: { id: number; name: string } | null;
  contact: { id: number; name: string | null; phone: string };
  template: string | null;
}

export interface MessageDetail extends MessageRow {
  whatsapp_message_id: string | null;
  content: string | null;
  pricing_category: string | null;
  billable: boolean | null;
  events: { type: string; at: string; pricing: { category?: string; billable?: boolean } | null }[];
}

export interface CampaignReportRow {
  id: number;
  name: string;
  status: string;
  is_mock: boolean;
  template: string | null;
  category: string | null;
  started_at: string | null;
  completed_at: string | null;
  recipients: number;
  skipped: number;
  submitted: number;
  delivered: number;
  read: number;
  failed: number;
  replies: number;
  opt_outs: number;
  delivered_rate: number | null;
  read_rate: number | null;
  failed_rate: number | null;
  reply_rate: number | null;
  opt_out_rate: number | null;
}

export interface ReportOverview {
  range: { from: string; to: string };
  totals: { submitted: number; delivered: number; read: number; failed: number; not_sent: number; replies: number; opt_outs: number };
  rates: { delivered: number | null; read: number | null; failed: number | null };
  daily: { day: string; sent: number; delivered: number; read: number; failed: number; replies: number }[];
  failures: { code: string; message: string | null; count: number }[];
  campaigns: CampaignReportRow[];
  mock_campaigns: number;
}
