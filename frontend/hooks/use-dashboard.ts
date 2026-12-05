"use client";

import { useQuery } from "@tanstack/react-query";
import { dashboardService } from "@/services/dashboard";

export function useDashboardStats(days: number) {
  return useQuery({
    queryKey: ["dashboard", "stats", days],
    queryFn: () => dashboardService.stats(days),
    refetchInterval: 30_000,
  });
}
