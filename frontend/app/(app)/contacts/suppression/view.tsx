"use client";

import { keepPreviousData, useQuery, useQueryClient } from "@tanstack/react-query";
import Link from "next/link";
import { useState } from "react";
import { toast } from "sonner";
import { CountrySelect } from "@/components/contacts/country-select";
import { Button } from "@/components/ui/button";
import { ConfirmDialog } from "@/components/ui/confirm";
import { Field, Select } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { Pagination } from "@/components/ui/pagination";
import { Panel, PanelHeader } from "@/components/ui/panel";
import { EmptyRow, Table, Td, Th } from "@/components/ui/table";
import { ApiError } from "@/lib/api";
import { errorMessage } from "@/lib/errors";
import { useDebounced } from "@/lib/use-debounced";
import { formatDateTime } from "@/lib/utils";
import { suppressionService } from "@/services/contacts";
import type { Suppression } from "@/types/contacts";

const REASONS: Record<string, string> = { opt_out: "Opted out", complaint: "Complaint", bounced: "Undeliverable", invalid: "Invalid number", manual: "Added by hand" };

export function SuppressionView() {
  const qc = useQueryClient();
  const [page, setPage] = useState(1);
  const [q, setQ] = useState("");
  const debounced = useDebounced(q);
  const list = useQuery({ queryKey: ["suppressions", debounced, page], queryFn: () => suppressionService.list({ q: debounced || undefined, page }), placeholderData: keepPreviousData });
  const [removing, setRemoving] = useState<Suppression | null>(null);

  const [phone, setPhone] = useState("");
  const [region, setRegion] = useState(process.env.NEXT_PUBLIC_DEFAULT_REGION || "US");
  const [reason, setReason] = useState("manual");
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const add = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      await suppressionService.add({ phone, region, reason });
      toast.success("Number added to the suppression list.");
      setPhone("");
      qc.invalidateQueries({ queryKey: ["suppressions"] });
      qc.invalidateQueries({ queryKey: ["contacts"] });
    } catch (err) {
      setError(err instanceof ApiError ? (err.errors.phone?.[0] ?? err.message) : errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="grid gap-4 lg:grid-cols-[1fr_320px]">
      <Panel className="overflow-hidden">
        <PanelHeader
          title="Suppressed numbers"
          description="These numbers never receive campaign messages, whatever their consent or segment."
          actions={<Input value={q} onChange={(e) => { setQ(e.target.value); setPage(1); }} placeholder="Search number" aria-label="Search suppressed numbers" className="h-8 w-44" />}
        />
        <Table>
          <thead>
            <tr>
              <Th>Number</Th>
              <Th>Reason</Th>
              <Th className="hidden sm:table-cell">Source</Th>
              <Th>Since</Th>
              <Th className="w-10" />
            </tr>
          </thead>
          <tbody>
            {list.data?.data.length === 0 ? (
              <EmptyRow colSpan={5}>No suppressed numbers.</EmptyRow>
            ) : (
              list.data?.data.map((s) => (
                <tr key={s.id}>
                  <Td className="tabular">{s.contact_id ? <Link href={`/contacts/${s.contact_id}`} className="text-ink hover:text-accent">{s.phone}</Link> : s.phone}</Td>
                  <Td>{REASONS[s.reason] ?? s.reason}</Td>
                  <Td className="hidden sm:table-cell">{s.source ?? "—"}</Td>
                  <Td className="whitespace-nowrap text-[13px]">{formatDateTime(s.suppressed_at)}</Td>
                  <Td>
                    <Button variant="ghost" size="icon" aria-label={`Remove ${s.phone}`} onClick={() => setRemoving(s)}>
                      <i className="bi bi-x-lg" aria-hidden />
                    </Button>
                  </Td>
                </tr>
              ))
            )}
          </tbody>
        </Table>
        {list.data ? <Pagination page={list.data.meta.current_page} lastPage={list.data.meta.last_page} total={list.data.meta.total} perPage={list.data.meta.per_page} onPage={setPage} /> : null}
      </Panel>

      <Panel className="self-start">
        <PanelHeader title="Suppress a number" />
        <form onSubmit={add} className="space-y-3 p-4" noValidate>
          <Field id="s-region" label="Country for numbers without a code">
            <CountrySelect id="s-region" value={region} onChange={setRegion} />
          </Field>
          <Field id="s-phone" label="Number" error={error ?? undefined}>
            <Input id="s-phone" inputMode="tel" value={phone} onChange={(e) => setPhone(e.target.value)} aria-invalid={!!error} />
          </Field>
          <Field id="s-reason" label="Reason">
            <Select id="s-reason" value={reason} onChange={(e) => setReason(e.target.value)}>
              {Object.entries(REASONS).map(([v, l]) => (
                <option key={v} value={v}>
                  {l}
                </option>
              ))}
            </Select>
          </Field>
          <Button type="submit" className="w-full" disabled={busy || !phone}>
            {busy ? "Adding…" : "Suppress number"}
          </Button>
        </form>
      </Panel>

      <ConfirmDialog
        open={!!removing}
        onOpenChange={(o) => !o && setRemoving(null)}
        title={`Remove ${removing?.phone} from the suppression list?`}
        body={
          removing?.reason === "opt_out"
            ? "This person opted out. Removing the number does not re-subscribe them: they stay opted out until a new, evidenced opt-in is recorded on their contact page."
            : "The number can receive campaigns again if the contact has opted in."
        }
        confirmLabel="Remove"
        onConfirm={async () => {
          await suppressionService.remove(removing!.id);
          toast.success("Removed from the suppression list.");
          qc.invalidateQueries({ queryKey: ["suppressions"] });
          qc.invalidateQueries({ queryKey: ["contacts"] });
        }}
      />
    </div>
  );
}
