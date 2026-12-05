"use client";

import { keepPreviousData, useQuery } from "@tanstack/react-query";
import Link from "next/link";
import { useState } from "react";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent } from "@/components/ui/dialog";
import { Select } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { Pagination } from "@/components/ui/pagination";
import { Panel } from "@/components/ui/panel";
import { PasswordExportDialog } from "@/components/ui/password-export";
import { Skeleton } from "@/components/ui/skeleton";
import { EmptyRow, Table, Td, Th } from "@/components/ui/table";
import { useDebounced } from "@/lib/use-debounced";
import { cn, formatDateTime, formatNumber } from "@/lib/utils";
import { reportsService, type MessageFilters } from "@/services/inbox";
import type { MessageRow } from "@/types/inbox";

const STATUS_LABEL: Record<string, string> = { accepted: "Accepted", sent: "Sent", delivered: "Delivered", read: "Read", failed: "Failed", received: "Received" };
const PURPOSE_LABEL: Record<string, string> = { campaign: "Campaign", test: "Test", inbox: "Inbox" };

function StatusText({ s }: { s: string }) {
  return <span className={cn(s === "failed" && "text-danger", (s === "delivered" || s === "read") && "text-accent")}>{STATUS_LABEL[s] ?? s}</span>;
}

export function MessagesView() {
  const [f, setF] = useState<MessageFilters>({});
  const [q, setQ] = useState("");
  const query = useDebounced(q, 300);
  const [page, setPage] = useState(1);
  const [openId, setOpenId] = useState<number | null>(null);
  const [exporting, setExporting] = useState(false);
  const filters = { ...f, q: query || undefined };
  const list = useQuery({ queryKey: ["messages", filters, page], queryFn: () => reportsService.messages({ ...filters, page }), placeholderData: keepPreviousData });
  const set = (k: keyof MessageFilters, v: string) => {
    setF({ ...f, [k]: v || undefined });
    setPage(1);
  };

  return (
    <div className="space-y-4">
      <Panel className="overflow-hidden">
        <div className="flex flex-wrap items-center gap-2 border-b border-line px-3 py-2.5">
          <Input type="search" placeholder="Name, number or message id" aria-label="Search messages" value={q} onChange={(e) => { setQ(e.target.value); setPage(1); }} className="h-8 w-56" />
          <Select aria-label="Direction" value={f.direction ?? ""} onChange={(e) => set("direction", e.target.value)} className="h-8 w-32 py-0 text-[13px]">
            <option value="">Both ways</option>
            <option value="outbound">Sent</option>
            <option value="inbound">Received</option>
          </Select>
          <Select aria-label="Type" value={f.purpose ?? ""} onChange={(e) => set("purpose", e.target.value)} className="h-8 w-32 py-0 text-[13px]">
            <option value="">All types</option>
            <option value="campaign">Campaign</option>
            <option value="inbox">Inbox</option>
            <option value="test">Test</option>
          </Select>
          <Select aria-label="Status" value={f.status ?? ""} onChange={(e) => set("status", e.target.value)} className="h-8 w-32 py-0 text-[13px]">
            <option value="">Any status</option>
            {Object.entries(STATUS_LABEL).map(([k, v]) => (
              <option key={k} value={k}>
                {v}
              </option>
            ))}
          </Select>
          <Input type="date" aria-label="From" value={f.from ?? ""} onChange={(e) => set("from", e.target.value)} className="h-8 w-36" />
          <Input type="date" aria-label="To" value={f.to ?? ""} onChange={(e) => set("to", e.target.value)} className="h-8 w-36" />
          <Button variant="secondary" size="sm" className="ml-auto" onClick={() => setExporting(true)}>
            <i className="bi bi-download" aria-hidden /> Export
          </Button>
        </div>
        <Table>
          <thead>
            <tr>
              <Th>Time</Th>
              <Th>Contact</Th>
              <Th className="hidden md:table-cell">What</Th>
              <Th>Status</Th>
              <Th className="hidden lg:table-cell">Detail</Th>
            </tr>
          </thead>
          <tbody>
            {list.isPending ? (
              <tr>
                <Td colSpan={5}>
                  <Skeleton className="h-5" />
                </Td>
              </tr>
            ) : !list.data?.data.length ? (
              <EmptyRow colSpan={5}>No messages match.</EmptyRow>
            ) : (
              list.data.data.map((m) => <Row key={m.id} m={m} onOpen={() => setOpenId(m.id)} />)
            )}
          </tbody>
        </Table>
        {list.data && list.data.meta.last_page > 1 ? (
          <Pagination page={list.data.meta.current_page} lastPage={list.data.meta.last_page} total={list.data.meta.total} perPage={list.data.meta.per_page} onPage={setPage} />
        ) : list.data ? (
          <p className="px-4 py-3 text-[13px] text-muted">{formatNumber(list.data.meta.total)} messages</p>
        ) : null}
        {list.data?.meta.total_capped ? <p className="px-4 pb-3 text-2xs text-muted">More than 10,000 messages match. Narrow by date, type or status to see them all.</p> : null}
      </Panel>
      <MessageDialog id={openId} onClose={() => setOpenId(null)} />
      <PasswordExportDialog
        open={exporting}
        onOpenChange={setExporting}
        title="Export message history"
        description={`${list.data?.meta.total_capped ? "More than 10,000" : formatNumber(list.data?.meta.total ?? 0)} messages matching the current filters will be downloaded as CSV. The file contains phone numbers; exports are recorded in the audit log.`}
        url={reportsService.messagesExportUrl(filters)}
      />
    </div>
  );
}

function Row({ m, onOpen }: { m: MessageRow; onOpen: () => void }) {
  return (
    <tr className="cursor-pointer hover:bg-canvas/70" onClick={onOpen}>
      <Td className="whitespace-nowrap text-[13px]">
        <button type="button" className="text-left hover:text-accent" onClick={onOpen}>
          {formatDateTime(m.created_at)}
        </button>
      </Td>
      <Td>
        <span className="flex items-center gap-1.5">
          <i className={cn("bi text-muted", m.direction === "inbound" ? "bi-arrow-down-left" : "bi-arrow-up-right")} aria-label={m.direction === "inbound" ? "Received" : "Sent"} />
          <span className="text-ink">{m.contact.name || m.contact.phone}</span>
        </span>
        {m.contact.name ? <span className="tabular block pl-5 text-2xs text-muted">{m.contact.phone}</span> : null}
      </Td>
      <Td className="hidden text-[13px] md:table-cell">
        {PURPOSE_LABEL[m.purpose] ?? m.purpose}
        {m.campaign ? <span className="text-muted">: {m.campaign.name}</span> : m.template ? <span className="text-muted">: {m.template}</span> : <span className="text-muted">, {m.type}</span>}
        {m.transport === "mock" ? <Badge tone="warn" className="ml-1.5">mock</Badge> : null}
      </Td>
      <Td className="text-[13px]">
        <StatusText s={m.status} />
      </Td>
      <Td className="hidden max-w-xs text-[13px] text-muted lg:table-cell">
        <span className="line-clamp-1">{m.error_message ?? (m.read_at ? `Read ${formatDateTime(m.read_at)}` : m.delivered_at ? `Delivered ${formatDateTime(m.delivered_at)}` : "")}</span>
      </Td>
    </tr>
  );
}

function MessageDialog({ id, onClose }: { id: number | null; onClose: () => void }) {
  const d = useQuery({ queryKey: ["message", id], queryFn: () => reportsService.message(id!), enabled: !!id });
  const m = d.data;
  return (
    <Dialog open={!!id} onOpenChange={(o) => !o && onClose()}>
      <DialogContent title={m ? `${m.direction === "inbound" ? "Received from" : "Sent to"} ${m.contact.name || m.contact.phone}` : "Message"} description={m ? formatDateTime(m.created_at) : undefined} className="max-w-xl">
        {!m ? (
          <Skeleton className="h-40" />
        ) : (
          <div className="space-y-4 text-[13px]">
            {m.content ? <p className="whitespace-pre-wrap rounded-[var(--radius-control)] bg-canvas p-3 text-sm text-ink">{m.content}</p> : null}
            <dl className="grid grid-cols-[130px_1fr] gap-x-3 gap-y-1">
              <dt className="text-muted">Contact</dt>
              <dd>
                <Link href={`/contacts/${m.contact.id}`} className="text-accent hover:underline">
                  {m.contact.name || m.contact.phone}
                </Link>{" "}
                <span className="tabular text-muted">{m.contact.phone}</span>
              </dd>
              <dt className="text-muted">Type</dt>
              <dd>
                {PURPOSE_LABEL[m.purpose]}
                {m.campaign ? (
                  <>
                    {": "}
                    <Link href={`/campaigns/${m.campaign.id}`} className="text-accent hover:underline">
                      {m.campaign.name}
                    </Link>
                  </>
                ) : null}
                {m.template ? `, template ${m.template}` : ""}
                {m.transport === "mock" ? " (mock: never reached WhatsApp)" : ""}
              </dd>
              <dt className="text-muted">Status</dt>
              <dd>
                <StatusText s={m.status} />
                {m.error_code ? ` (code ${m.error_code})` : ""}
              </dd>
              {m.error_message ? (
                <>
                  <dt className="text-muted">Error</dt>
                  <dd className="text-danger">{m.error_message}</dd>
                </>
              ) : null}
              {m.pricing_category ? (
                <>
                  <dt className="text-muted">Pricing</dt>
                  <dd>
                    {m.pricing_category.toLowerCase()}
                    {m.billable === false ? ", not billable" : m.billable ? ", billable" : ""}
                  </dd>
                </>
              ) : null}
              <dt className="text-muted">WhatsApp id</dt>
              <dd className="break-all font-mono text-2xs text-muted">{m.whatsapp_message_id ?? "–"}</dd>
            </dl>
            {m.direction === "outbound" ? (
              <div>
                <p className="mb-1.5 font-medium text-ink">Delivery events from Meta</p>
                {m.events.length ? (
                  <ol className="space-y-1 border-l-2 border-line pl-3">
                    {m.events.map((e, i) => (
                      <li key={i} className="flex justify-between gap-3">
                        <StatusText s={e.type} />
                        <span className="text-muted">{formatDateTime(e.at)}</span>
                      </li>
                    ))}
                  </ol>
                ) : (
                  <p className="text-muted">No status update received yet.</p>
                )}
              </div>
            ) : null}
          </div>
        )}
      </DialogContent>
    </Dialog>
  );
}
