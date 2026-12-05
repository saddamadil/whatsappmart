"use client";

import { useQuery } from "@tanstack/react-query";
import Link from "next/link";
import { useParams } from "next/navigation";
import { Panel } from "@/components/ui/panel";
import { Skeleton } from "@/components/ui/skeleton";
import { errorMessage } from "@/lib/errors";
import { campaignsService } from "@/services/campaigns";
import { CampaignMonitor } from "./campaign-monitor";
import { CampaignWizard } from "./campaign-wizard";

/** A campaign that was never launched opens in the wizard; a launched one opens its live progress. */
export function CampaignPage() {
  const { id } = useParams<{ id: string }>();
  const campaignId = Number(id);
  const campaign = useQuery({
    queryKey: ["campaign", campaignId],
    queryFn: () => campaignsService.get(campaignId),
    refetchInterval: (q) => (q.state.data && ["APPROVED", "QUEUED", "SENDING"].includes(q.state.data.status) ? 3000 : false),
  });

  return (
    <div className="space-y-4">
      <Link href="/campaigns" className="inline-flex items-center gap-1 text-[13px] text-muted hover:text-ink">
        <i className="bi bi-arrow-left" aria-hidden /> Campaigns
      </Link>
      {campaign.isError ? (
        <Panel className="p-5">
          <p className="font-semibold">Couldn&apos;t load this campaign.</p>
          <p className="mt-1 text-sm text-muted">{errorMessage(campaign.error)}</p>
        </Panel>
      ) : !campaign.data ? (
        <Skeleton className="h-96" />
      ) : campaign.data.launched || !campaign.data.editable && campaign.data.status !== "VALIDATING" ? (
        <CampaignMonitor campaign={campaign.data} />
      ) : (
        <CampaignWizard key={campaign.data.id} campaign={campaign.data} />
      )}
    </div>
  );
}
