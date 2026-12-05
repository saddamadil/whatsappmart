"use client";

import { useQuery, useQueryClient } from "@tanstack/react-query";
import { useState } from "react";
import { toast } from "sonner";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Panel, PanelHeader } from "@/components/ui/panel";
import { Skeleton } from "@/components/ui/skeleton";
import { TemplatePreview } from "@/components/whatsapp/template-preview";
import { ApiError } from "@/lib/api";
import { errorMessage } from "@/lib/errors";
import { cn, formatNumber } from "@/lib/utils";
import { campaignsService } from "@/services/campaigns";
import type { CampaignDetail, Review } from "@/types/campaigns";

function newKey() {
  return typeof crypto !== "undefined" && "randomUUID" in crypto ? crypto.randomUUID() : `k-${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

/** Step 4: every check, the numbers that matter, real sample messages, and an explicit confirmation. */
export function ReviewStep({ campaign, onEdit, onLaunched }: { campaign: CampaignDetail; onEdit: (step: number) => void; onLaunched: () => void }) {
  const qc = useQueryClient();
  const [confirmed, setConfirmed] = useState(false);
  const [launching, setLaunching] = useState(false);
  const [key] = useState(newKey);

  // Runs every check on the server (and moves the campaign to "ready" when nothing blocks it).
  const query = useQuery({
    queryKey: ["campaign-review", campaign.id],
    queryFn: async () => {
      const r = await campaignsService.review(campaign.id);
      qc.setQueryData(["campaign", campaign.id], r.campaign);
      return r.review;
    },
    gcTime: 0,
    refetchOnWindowFocus: false,
    retry: false,
  });
  const review: Review | undefined = query.data;
  const checking = query.isFetching;
  const error = query.error ? errorMessage(query.error) : null;
  const check = () => {
    setConfirmed(false);
    query.refetch();
  };

  const launch = async () => {
    if (!review) return;
    setLaunching(true);
    try {
      await campaignsService.launch(campaign.id, { idempotency_key: key, confirm: true, confirmed_count: review.counts.eligible });
      toast.success("Campaign launched. Sending starts once the audience is prepared.");
      qc.invalidateQueries({ queryKey: ["campaigns"] });
      onLaunched();
    } catch (e) {
      toast.error(errorMessage(e));
      if (e instanceof ApiError && (e.status === 409 || e.status === 422)) check();
    } finally {
      setLaunching(false);
    }
  };

  if (checking && !review) return <Skeleton className="h-96" />;
  if (error && !review) {
    return (
      <Panel className="p-5 text-sm">
        <p className="font-semibold">The check didn&apos;t run.</p>
        <p className="mt-1 text-muted">{error}</p>
        <Button variant="secondary" size="sm" className="mt-3" onClick={check}>
          Try again
        </Button>
      </Panel>
    );
  }
  if (!review) return null;

  const ready = review.blocking.length === 0;
  const skipped = Object.entries(review.counts.skipped).filter(([, n]) => n > 0);
  const template = campaign.template_detail;
  const sample = review.samples[0];

  return (
    <div className={cn("space-y-4", checking && "opacity-70")}>
      {review.mock ? (
        <p className="rounded-[var(--radius-control)] border border-warn/30 bg-warn-soft px-4 py-3 text-[13px] text-warn">
          <strong>Mock mode.</strong> Launching runs the full pipeline, but nothing is sent to WhatsApp and the campaign is marked as a mock run.
        </p>
      ) : null}

      {review.blocking.length ? (
        <Panel className="border-danger/30">
          <PanelHeader title="Fix these before launching" />
          <ul className="space-y-1.5 p-4 text-[13px] text-danger">
            {review.blocking.map((m) => (
              <li key={m} className="flex gap-2">
                <i className="bi bi-x-circle mt-0.5" aria-hidden />
                {m}
              </li>
            ))}
          </ul>
          <div className="flex flex-wrap gap-2 border-t border-line px-4 py-3">
            <Button variant="secondary" size="sm" onClick={() => onEdit(0)}>
              Edit audience
            </Button>
            <Button variant="secondary" size="sm" onClick={() => onEdit(1)}>
              Edit template
            </Button>
            <Button variant="secondary" size="sm" onClick={() => onEdit(2)}>
              Edit personalization
            </Button>
            <Button variant="ghost" size="sm" onClick={check}>
              Check again
            </Button>
          </div>
        </Panel>
      ) : null}

      <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_380px]">
        <div className="space-y-4">
          <Panel>
            <PanelHeader title="Audience" actions={<Button variant="ghost" size="sm" onClick={() => onEdit(0)}>Edit</Button>} />
            <div className="grid gap-4 p-4 sm:grid-cols-[auto_1fr]">
              <div className="sm:pr-6">
                <p className="tabular text-3xl font-semibold text-ink">{formatNumber(review.counts.eligible)}</p>
                <p className="text-[13px] text-muted">opted-in contacts will receive it</p>
              </div>
              <dl className="space-y-1 text-[13px]">
                <Row label="Matching contacts" value={formatNumber(review.counts.total)} />
                {skipped.length ? (
                  skipped.map(([k, n]) => <Row key={k} label={review.reason_labels[k] ?? k} value={`${formatNumber(n)} left out`} muted />)
                ) : (
                  <Row label="Left out" value="None" muted />
                )}
                <Row label="Duplicate numbers" value="None (each number is stored once)" muted />
              </dl>
            </div>
          </Panel>

          <div className="grid gap-4 md:grid-cols-2">
            <Panel>
              <PanelHeader title="WhatsApp number" />
              <dl className="space-y-1 p-4 text-[13px]">
                <Row label="Number" value={review.account?.display_phone ?? "Not connected"} />
                <Row label="Health" value={review.account?.health_status ?? "–"} />
                <Row label="Quality" value={review.account?.quality_rating ?? "Not rated"} />
                <Row label="Template" value={review.template ? `${review.template.name} (${review.template.status.toLowerCase()})` : "–"} />
              </dl>
            </Panel>
            <Panel>
              <PanelHeader title="Capacity" />
              <dl className="space-y-1 p-4 text-[13px]">
                {review.capacity ? (
                  <>
                    <Row label="Meta limit, 24 hours" value={review.capacity.limit === null ? "Unlimited" : `${formatNumber(review.capacity.limit)} people`} />
                    <Row label="Used in the last 24 hours" value={formatNumber(review.capacity.used_24h)} />
                    <Row label="Available now" value={review.capacity.available === null ? "Unlimited" : formatNumber(review.capacity.available)} />
                    <Row label="Speed" value={`${formatNumber(review.capacity.throughput_mps)} per second, about ${formatNumber(Math.max(1, review.capacity.estimated_minutes))} min`} />
                  </>
                ) : (
                  <p className="text-muted">Connect a number to see capacity.</p>
                )}
              </dl>
            </Panel>
          </div>

          <Panel>
            <PanelHeader title="Estimated charges" />
            <div className="p-4 text-[13px]">
              {review.cost && review.cost.amount !== null ? (
                <p>
                  <span className="tabular text-lg font-semibold text-ink">
                    {review.cost.currency} {review.cost.amount.toLocaleString(undefined, { minimumFractionDigits: 2 })}
                  </span>{" "}
                  <span className="text-muted">
                    for {formatNumber(review.cost.priced_contacts)} {review.cost.category.toLowerCase()} messages, if all are delivered
                    {review.cost.unpriced_contacts ? `; ${formatNumber(review.cost.unpriced_contacts)} in countries without a rate set` : ""}.
                  </span>
                </p>
              ) : (
                <p className="text-muted">No rate is set, so there is no estimate. {review.cost?.note}</p>
              )}
            </div>
          </Panel>

          {review.warnings.length ? (
            <Panel>
              <PanelHeader title="Worth knowing" />
              <ul className="space-y-1.5 p-4 text-[13px] text-ink-soft">
                {review.warnings.map((m) => (
                  <li key={m} className="flex gap-2">
                    <i className="bi bi-info-circle mt-0.5 text-warn" aria-hidden />
                    {m}
                  </li>
                ))}
              </ul>
            </Panel>
          ) : null}
        </div>

        <div className="space-y-4">
          {template ? (
            <Panel>
              <PanelHeader
                title="Sample message"
                description={sample ? `As ${sample.contact.name || sample.contact.phone} will see it` : "No eligible contact to preview"}
                actions={<Button variant="ghost" size="sm" onClick={() => onEdit(2)}>Edit</Button>}
              />
              <div className="space-y-3 p-3">
                <TemplatePreview
                  components={template.components}
                  values={{ header: sample?.values.header, body: sample?.values.body, mediaLink: campaign.media?.link }}
                />
                {review.samples.length > 1 ? (
                  <ul className="space-y-1 text-[13px] text-ink-soft">
                    {review.samples.slice(1).map((s) => (
                      <li key={s.contact.id} className="line-clamp-2">
                        <span className="font-medium text-ink">{s.contact.name || s.contact.phone}:</span> {s.rendered.body}
                      </li>
                    ))}
                  </ul>
                ) : null}
              </div>
            </Panel>
          ) : null}

          <Panel className={cn(ready ? "border-accent/40" : "")}>
            <PanelHeader title="Launch" />
            <div className="space-y-3 p-4">
              {ready ? (
                <>
                  <label className="flex items-start gap-2 text-[13px] text-ink">
                    <input type="checkbox" className="mt-0.5 size-4 accent-[var(--color-accent)]" checked={confirmed} onChange={(e) => setConfirmed(e.target.checked)} />
                    <span>
                      Send <strong>{template?.name}</strong> to <strong>{formatNumber(review.counts.eligible)}</strong> opted-in contacts now. I understand this can&apos;t be undone for
                      messages already sent.
                    </span>
                  </label>
                  <Button className="w-full" size="lg" disabled={!confirmed || launching || checking} onClick={launch}>
                    <i className="bi bi-send" aria-hidden /> {launching ? "Launching…" : `Launch to ${formatNumber(review.counts.eligible)} contacts`}
                  </Button>
                  <p className="text-2xs text-muted">You can pause or cancel while it sends. Consent and suppression are checked again for every message.</p>
                </>
              ) : (
                <p className="text-[13px] text-muted">Launch becomes available once the problems above are fixed.</p>
              )}
              <div className="flex items-center justify-between text-2xs text-muted">
                <span>Checked {new Date(review.checked_at).toLocaleTimeString()}</span>
                <button type="button" className="font-medium text-accent hover:underline" onClick={check} disabled={checking}>
                  {checking ? "Checking…" : "Check again"}
                </button>
              </div>
            </div>
          </Panel>
          {review.template ? (
            <p className="text-2xs text-muted">
              <Badge tone="neutral">{review.template.category.toLowerCase()}</Badge> template, {review.template.language}
            </p>
          ) : null}
        </div>
      </div>
    </div>
  );
}

function Row({ label, value, muted }: { label: string; value: string; muted?: boolean }) {
  return (
    <div className="flex justify-between gap-3">
      <dt className="text-ink-soft">{label}</dt>
      <dd className={cn("tabular text-right", muted ? "text-muted" : "text-ink")}>{value}</dd>
    </div>
  );
}
