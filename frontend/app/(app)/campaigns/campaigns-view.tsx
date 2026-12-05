"use client";

import { keepPreviousData, useQuery } from "@tanstack/react-query";
import Link from "next/link";
import { usePathname, useRouter, useSearchParams } from "next/navigation";
import { useState } from "react";
import { toast } from "sonner";
import { ACTIVE, CampaignStatusBadge, ProgressBar } from "@/components/campaigns/status";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogFooter } from "@/components/ui/dialog";
import { Field } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { Pagination } from "@/components/ui/pagination";
import { Panel } from "@/components/ui/panel";
import { Skeleton } from "@/components/ui/skeleton";
import { EmptyRow, Table, Td, Th } from "@/components/ui/table";
import { errorMessage } from "@/lib/errors";
import { useDebounced } from "@/lib/use-debounced";
import { cn, formatDateTime, formatNumber } from "@/lib/utils";
import { campaignsService } from "@/services/campaigns";
import type { CampaignTab } from "@/types/campaigns";

const TABS: { value: CampaignTab; label: string }[] = [
  { value: "all", label: "All" },
  { value: "drafts", label: "Drafts" },
  { value: "active", label: "Active" },
  { value: "paused", label: "Paused" },
  { value: "completed", label: "Completed" },
  { value: "failed", label: "Failed" },
  { value: "cancelled", label: "Cancelled" },
];

export function CampaignsView() {
  const router = useRouter();
  const pathname = usePathname();
  const params = useSearchParams();
  const tab = (params.get("tab") as CampaignTab) || "all";
  const page = Number(params.get("page") || 1);
  const [q, setQ] = useState("");
  const query = useDebounced(q, 300);
  const [creating, setCreating] = useState(false);

  const list = useQuery({
    queryKey: ["campaigns", tab, page, query],
    queryFn: () => campaignsService.list({ tab, page, q: query }),
    placeholderData: keepPreviousData,
    refetchInterval: (qr) => (qr.state.data?.data.some((c) => ACTIVE.includes(c.status)) ? 4000 : false),
  });
  const setParam = (next: Record<string, string | null>) => {
    const p = new URLSearchParams(params.toString());
    for (const [k, v] of Object.entries(next)) {
      if (v) p.set(k, v);
      else p.delete(k);
    }
    router.replace(`${pathname}?${p.toString()}`);
  };
  const tabs = list.data?.meta.tabs;

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <p className="max-w-2xl text-sm text-muted">Campaigns send one approved template to an audience. Nothing is sent until you review the numbers and confirm the launch.</p>
        <Button onClick={() => setCreating(true)}>
          <i className="bi bi-plus-lg" aria-hidden /> New campaign
        </Button>
      </div>

      <Panel className="overflow-hidden">
        <div className="flex flex-wrap items-center justify-between gap-3 border-b border-line px-3 py-2">
          <nav aria-label="Campaign status" className="-mb-2 flex gap-1 overflow-x-auto">
            {TABS.map((t) => (
              <button
                key={t.value}
                type="button"
                onClick={() => setParam({ tab: t.value === "all" ? null : t.value, page: null })}
                aria-current={tab === t.value ? "page" : undefined}
                className={cn(
                  "whitespace-nowrap border-b-2 px-2.5 pb-2 pt-1 text-[13px] font-medium",
                  tab === t.value ? "border-accent text-ink" : "border-transparent text-muted hover:text-ink",
                )}
              >
                {t.label}
                {tabs && tabs[t.value] ? <span className="tabular ml-1.5 text-2xs text-muted">{formatNumber(tabs[t.value])}</span> : null}
              </button>
            ))}
          </nav>
          <Input type="search" placeholder="Search by name" aria-label="Search campaigns" value={q} onChange={(e) => setQ(e.target.value)} className="h-8 w-56" />
        </div>
        <Table>
          <thead>
            <tr>
              <Th>Campaign</Th>
              <Th className="hidden md:table-cell">Template</Th>
              <Th className="w-56">Progress</Th>
              <Th className="hidden text-right lg:table-cell">Delivered</Th>
              <Th className="hidden text-right lg:table-cell">Replies</Th>
              <Th className="hidden xl:table-cell">Updated</Th>
            </tr>
          </thead>
          <tbody>
            {list.isPending ? (
              <tr>
                <Td colSpan={6}>
                  <Skeleton className="h-5" />
                </Td>
              </tr>
            ) : !list.data?.data.length ? (
              <EmptyRow colSpan={6}>
                {tab === "all" && !query ? "No campaigns yet. Create one to choose an audience and a template." : "No campaigns here."}
              </EmptyRow>
            ) : (
              list.data.data.map((c) => {
                const launched = !["DRAFT", "VALIDATING", "READY_FOR_REVIEW"].includes(c.status);
                return (
                  <tr key={c.id} className="hover:bg-canvas/70">
                    <Td>
                      <Link href={`/campaigns/${c.id}`} className="font-medium text-ink hover:text-accent">
                        {c.name}
                      </Link>
                      <div className="mt-0.5 flex flex-wrap items-center gap-1.5">
                        <CampaignStatusBadge status={c.status} />
                        {c.is_mock ? <span className="text-2xs text-warn">Mock run</span> : null}
                      </div>
                    </Td>
                    <Td className="hidden text-[13px] md:table-cell">
                      {c.template ? (
                        <>
                          <span className="text-ink">{c.template.name}</span> <span className="text-muted">{c.template.language}</span>
                        </>
                      ) : (
                        <span className="text-muted">Not chosen</span>
                      )}
                    </Td>
                    <Td>
                      {launched ? (
                        <div className="space-y-1">
                          <ProgressBar value={c.progress} tone={c.status === "PAUSED" ? "warn" : "accent"} />
                          <p className="tabular text-2xs text-muted">
                            {formatNumber(c.processed)} of {formatNumber(c.counts.recipients)} processed
                          </p>
                        </div>
                      ) : (
                        <span className="text-[13px] text-muted">{c.eligible_at_review !== null ? `${formatNumber(c.eligible_at_review)} ready to receive` : "Not reviewed yet"}</span>
                      )}
                    </Td>
                    <Td className="tabular hidden text-right lg:table-cell">{launched ? formatNumber(c.counts.delivered) : "–"}</Td>
                    <Td className="tabular hidden text-right lg:table-cell">{launched ? formatNumber(c.counts.replies) : "–"}</Td>
                    <Td className="hidden whitespace-nowrap text-[13px] xl:table-cell">{formatDateTime(c.updated_at)}</Td>
                  </tr>
                );
              })
            )}
          </tbody>
        </Table>
        {list.data && list.data.meta.last_page > 1 ? (
          <Pagination
            page={list.data.meta.current_page}
            lastPage={list.data.meta.last_page}
            total={list.data.meta.total}
            perPage={list.data.meta.per_page}
            onPage={(p) => setParam({ page: String(p) })}
          />
        ) : null}
      </Panel>

      <NewCampaignDialog open={creating} onClose={() => setCreating(false)} onCreated={(id) => router.push(`/campaigns/${id}`)} />
    </div>
  );
}

function NewCampaignDialog({ open, onClose, onCreated }: { open: boolean; onClose: () => void; onCreated: (id: number) => void }) {
  const [name, setName] = useState("");
  const [busy, setBusy] = useState(false);
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
      <DialogContent title="New campaign" description="Give it a name you'll recognise in reports. You can change it later.">
        <form
          onSubmit={async (e) => {
            e.preventDefault();
            setBusy(true);
            try {
              const c = await campaignsService.create({ name: name.trim() });
              setName("");
              onCreated(c.id);
            } catch (err) {
              toast.error(errorMessage(err));
            } finally {
              setBusy(false);
            }
          }}
          className="space-y-3"
        >
          <Field id="c-name" label="Name">
            <Input id="c-name" value={name} onChange={(e) => setName(e.target.value)} maxLength={190} placeholder="December offer, opted-in buyers" autoFocus />
          </Field>
          <DialogFooter>
            <Button type="button" variant="secondary" onClick={onClose}>
              Cancel
            </Button>
            <Button type="submit" disabled={busy || !name.trim()}>
              {busy ? "Creating…" : "Create and choose audience"}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
