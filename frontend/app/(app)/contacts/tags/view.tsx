"use client";

import { useQuery, useQueryClient } from "@tanstack/react-query";
import Link from "next/link";
import { useState } from "react";
import { toast } from "sonner";
import { TagChip } from "@/components/contacts/badges";
import { Button } from "@/components/ui/button";
import { ConfirmDialog } from "@/components/ui/confirm";
import { Input } from "@/components/ui/input";
import { Panel, PanelHeader } from "@/components/ui/panel";
import { EmptyRow, Table, Td, Th } from "@/components/ui/table";
import { errorMessage } from "@/lib/errors";
import { formatNumber } from "@/lib/utils";
import { tagsService } from "@/services/contacts";
import type { Tag } from "@/types/contacts";

const SWATCHES = ["#0b6e4f", "#2457a6", "#9a5a06", "#b42318", "#6941c6", "#0e7490", "#64748b"];

export function TagsView() {
  const qc = useQueryClient();
  const tags = useQuery({ queryKey: ["tags"], queryFn: tagsService.list });
  const [name, setName] = useState("");
  const [color, setColor] = useState(SWATCHES[0]);
  const [busy, setBusy] = useState(false);
  const [removing, setRemoving] = useState<Tag | null>(null);
  const refresh = () => qc.invalidateQueries({ queryKey: ["tags"] });

  const create = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    try {
      await tagsService.create({ name: name.trim(), color });
      setName("");
      refresh();
    } catch (err) {
      toast.error(errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="max-w-3xl space-y-4">
      <Panel>
        <PanelHeader title="New tag" description="Tags are free labels. Imports can also create them from a Tags column." />
        <form onSubmit={create} className="flex flex-wrap items-center gap-3 p-4">
          <Input value={name} onChange={(e) => setName(e.target.value)} placeholder="e.g. Wholesale" aria-label="Tag name" className="h-9 max-w-64" maxLength={80} />
          <div role="radiogroup" aria-label="Tag colour" className="flex gap-1.5">
            {SWATCHES.map((s) => (
              <button
                key={s}
                type="button"
                role="radio"
                aria-checked={color === s}
                aria-label={`Colour ${s}`}
                onClick={() => setColor(s)}
                className={`h-6 w-6 rounded-full ring-offset-2 ${color === s ? "ring-2 ring-ink" : ""}`}
                style={{ background: s }}
              />
            ))}
          </div>
          <Button type="submit" disabled={busy || !name.trim()}>
            Add tag
          </Button>
        </form>
      </Panel>
      <Panel className="overflow-hidden">
        <Table>
          <thead>
            <tr>
              <Th>Tag</Th>
              <Th className="text-right">Contacts</Th>
              <Th className="w-10" />
            </tr>
          </thead>
          <tbody>
            {tags.data?.length === 0 ? (
              <EmptyRow colSpan={3}>No tags yet.</EmptyRow>
            ) : (
              tags.data?.map((t) => (
                <tr key={t.id}>
                  <Td>
                    <TagChip name={t.name} color={t.color} />
                  </Td>
                  <Td className="tabular text-right">
                    <Link href={`/contacts?tag_id=${t.id}`} className="hover:text-accent">
                      {formatNumber(t.contact_count)}
                    </Link>
                  </Td>
                  <Td>
                    <Button variant="ghost" size="icon" aria-label={`Delete tag ${t.name}`} onClick={() => setRemoving(t)}>
                      <i className="bi bi-trash3" aria-hidden />
                    </Button>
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
        title={`Delete the tag "${removing?.name}"?`}
        body={`It is removed from ${formatNumber(removing?.contact_count ?? 0)} contacts. The contacts themselves are not changed.`}
        confirmLabel="Delete tag"
        onConfirm={async () => {
          await tagsService.remove(removing!.id);
          refresh();
        }}
      />
    </div>
  );
}
