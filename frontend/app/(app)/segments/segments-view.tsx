"use client";

import { useQuery, useQueryClient } from "@tanstack/react-query";
import Link from "next/link";
import { useState } from "react";
import { toast } from "sonner";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { ConfirmDialog } from "@/components/ui/confirm";
import { Panel } from "@/components/ui/panel";
import { Skeleton } from "@/components/ui/skeleton";
import { EmptyRow, Table, Td, Th } from "@/components/ui/table";
import { errorMessage } from "@/lib/errors";
import { formatDateTime, formatNumber } from "@/lib/utils";
import { segmentsService } from "@/services/campaigns";
import type { Segment } from "@/types/campaigns";

export function SegmentsView() {
  const qc = useQueryClient();
  const segments = useQuery({ queryKey: ["segments"], queryFn: segmentsService.list });
  const [removing, setRemoving] = useState<Segment | null>(null);

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <p className="max-w-2xl text-sm text-muted">
          A segment is a saved set of rules. It updates as your contacts change, so the same segment can feed tomorrow&apos;s campaign. Opted-out, unconsented, suppressed and invalid numbers are always left out.
        </p>
        <Button asChild>
          <Link href="/segments/new">
            <i className="bi bi-plus-lg" aria-hidden /> New segment
          </Link>
        </Button>
      </div>
      <Panel className="overflow-hidden">
        <Table>
          <thead>
            <tr>
              <Th>Segment</Th>
              <Th className="text-right">Can receive</Th>
              <Th className="hidden md:table-cell">Counted</Th>
              <Th className="w-24" />
            </tr>
          </thead>
          <tbody>
            {segments.isPending ? (
              <tr>
                <Td colSpan={4}>
                  <Skeleton className="h-5" />
                </Td>
              </tr>
            ) : !segments.data?.length ? (
              <EmptyRow colSpan={4}>No segments yet. Create one, for example &quot;Opted-in retail buyers in Texas&quot;.</EmptyRow>
            ) : (
              segments.data.map((s) => (
                <tr key={s.id} className="hover:bg-canvas/70">
                  <Td>
                    <Link href={`/segments/${s.id}`} className="font-medium text-ink hover:text-accent">
                      {s.name}
                    </Link>
                    {s.in_use ? (
                      <Badge tone="info" className="ml-2">
                        Used by a campaign
                      </Badge>
                    ) : null}
                    <p className="line-clamp-1 text-[13px] text-muted">{s.summary}</p>
                  </Td>
                  <Td className="tabular text-right">{s.last_count === null ? "–" : formatNumber(s.last_count)}</Td>
                  <Td className="hidden whitespace-nowrap text-[13px] md:table-cell">{formatDateTime(s.last_counted_at)}</Td>
                  <Td>
                    <div className="flex justify-end gap-1">
                      <Button variant="ghost" size="icon" asChild aria-label={`Edit ${s.name}`}>
                        <Link href={`/segments/${s.id}`}>
                          <i className="bi bi-pencil" aria-hidden />
                        </Link>
                      </Button>
                      <Button variant="ghost" size="icon" aria-label={`Delete ${s.name}`} onClick={() => setRemoving(s)}>
                        <i className="bi bi-trash3" aria-hidden />
                      </Button>
                    </div>
                  </Td>
                </tr>
              ))
            )}
          </tbody>
        </Table>
      </Panel>
      <ConfirmDialog
        open={!!removing}
        onOpenChange={(o) => !o && setRemoving(null)}
        title={`Delete the segment "${removing?.name}"?`}
        body="Contacts are not affected. Campaigns already sent keep a frozen copy of the rules they used."
        confirmLabel="Delete segment"
        onConfirm={async () => {
          try {
            await segmentsService.remove(removing!.id);
            toast.success("Segment deleted.");
          } catch (e) {
            toast.error(errorMessage(e));
          }
          qc.invalidateQueries({ queryKey: ["segments"] });
        }}
      />
    </div>
  );
}
