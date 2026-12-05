export interface Admin {
  id: number;
  name: string;
  email: string;
  last_login_at: string | null;
}

export interface CapacityRow {
  whatsapp_account_id: number;
  display_phone: string | null;
  messaging_limit: string | null;
  used_24h: number;
  remaining_24h: number | null;
  quality_rating: string | null;
}

export interface DashboardStats {
  range_days: number;
  total_contacts: number;
  valid_opted_in_contacts: number;
  active_campaigns: number;
  messages_submitted: number;
  messages_delivered: number;
  messages_read: number;
  messages_failed: number;
  customer_replies: number;
  opt_outs: number;
  messaging_capacity: CapacityRow[];
}
