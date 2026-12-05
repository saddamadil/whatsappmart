"use client";

import { useQuery } from "@tanstack/react-query";
import Link from "next/link";
import { ImportStatusBadge } from "@/components/contacts/import-status";
import { Button } from "@/components/ui/button";
import { Panel } from "@/components/ui/panel";
import { Skeleton } from "@/components/ui/skeleton";
import { EmptyRow, Table, Td, Th } from "@/components/ui/table";
import { formatDateTime, formatNumber } from "@/lib/utils";
import { importsService } from "@/services/contacts";

export function ImportsList() {
  const q = useQuery({
    queryKey: ["imports"],
    queryFn: importsService.list,
    refetchInterval: (query) => (query.state.data?.some((i) => ["queued", "processing"].includes(i.status)) ? 3000 : false),
  });
  return (
    <div className="space-y-4">
      <div className="flex justify-end">
        <Button asChild>
          <Link href="/contacts/imports/new">
            <i className="bi bi-upload" aria-hidden /> Import a file
          </Link>
        </Button>
      </div>
      <Panel className="overflow-hidden">
        <Table>
          <thead>
            <tr>
              <Th>File</Th>
              <Th>Status</Th>
              <Th className="text-right">Rows</Th>
              <Th className="text-right">New</Th>
              <Th className="text-right">Existing</Th>
              <Th className="text-right">Invalid</Th>
              <Th>Uploaded</Th>
            </tr>
          </thead>
          <tbody>
            {q.isPending ? (
              <tr>
                <Td colSpan={7}>
                  <Skeleton className="h-5" />
                </Td>
              </tr>
            ) : !q.data?.length ? (
              <EmptyRow colSpan={7}>No imports yet.</EmptyRow>
            ) : (
              q.data.map((i) => (
                <tr key={i.id} className="hover:bg-canvas/70">
                  <Td>
                    <Link href={i.status === "uploaded" ? "/contacts/imports/new" : `/contacts/imports/${i.id}`} className="font-medium text-ink hover:text-accent">
                      {i.file_name}
                    </Link>
                  </Td>
                  <Td>
                    <ImportStatusBadge status={i.status} />
                  </Td>
                  <Td className="tabular text-right">{formatNumber(i.total_rows)}</Td>
                  <Td className="tabular text-right">{formatNumber(i.created_count)}</Td>
                  <Td className="tabular text-right">{formatNumber(i.duplicate_count)}</Td>
                  <Td className="tabular text-right">{formatNumber(i.invalid_count)}</Td>
                  <Td className="whitespace-nowrap text-[13px]">{formatDateTime(i.created_at)}</Td>
                </tr>
              ))
            )}
          </tbody>
        </Table>
      </Panel>
    </div>
  );
}
