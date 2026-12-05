import { api, type Envelope } from "@/lib/api";
import type { DashboardStats } from "@/types/api";

export const dashboardService = {
  stats: (days: number) => api<Envelope<DashboardStats>>("/dashboard/stats", { params: { days } }).then((r) => r.data),
};
