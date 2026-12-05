"use client";

import { useQuery, useQueryClient } from "@tanstack/react-query";
import Link from "next/link";
import { useState } from "react";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import { ConfirmDialog } from "@/components/ui/confirm";
import { Dialog, DialogContent, DialogFooter } from "@/components/ui/dialog";
import { Field, Textarea } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { Panel } from "@/components/ui/panel";
import { Skeleton } from "@/components/ui/skeleton";
import { EmptyRow, Table, Td, Th } from "@/components/ui/table";
import { ApiError } from "@/lib/api";
import { errorMessage } from "@/lib/errors";
import { formatDateTime, formatNumber } from "@/lib/utils";
import { groupsService } from "@/services/contacts";
import type { Group } from "@/types/contacts";

export function GroupsView() {
  const qc = useQueryClient();
  const groups = useQuery({ queryKey: ["groups"], queryFn: groupsService.list });
  const [editing, setEditing] = useState<Group | "new" | null>(null);
  const [removing, setRemoving] = useState<Group | null>(null);

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <p className="max-w-2xl text-sm text-muted">
          Groups are hand-picked lists. Add contacts from the contacts list (select, then Add to group) or during an import. Consent and suppression rules still apply when a group is used for a campaign.
        </p>
        <Button onClick={() => setEditing("new")}>
          <i className="bi bi-plus-lg" aria-hidden /> New group
        </Button>
      </div>
      <Panel className="overflow-hidden">
        <Table>
          <thead>
            <tr>
              <Th>Group</Th>
              <Th className="text-right">Contacts</Th>
              <Th className="hidden sm:table-cell">Created</Th>
              <Th className="w-24" />
            </tr>
          </thead>
          <tbody>
            {groups.isPending ? (
              <tr>
                <Td colSpan={4}>
                  <Skeleton className="h-5" />
                </Td>
              </tr>
            ) : !groups.data?.length ? (
              <EmptyRow colSpan={4}>No groups yet. Create one to organise contacts for campaigns.</EmptyRow>
            ) : (
              groups.data.map((g) => (
                <tr key={g.id} className="hover:bg-canvas/70">
                  <Td>
                    <Link href={`/contacts?group_id=${g.id}`} className="font-medium text-ink hover:text-accent">
                      {g.name}
                    </Link>
                    {g.description ? <p className="text-[13px] text-muted">{g.description}</p> : null}
                  </Td>
                  <Td className="tabular text-right">{formatNumber(g.member_count)}</Td>
                  <Td className="hidden whitespace-nowrap text-[13px] sm:table-cell">{formatDateTime(g.created_at)}</Td>
                  <Td>
                    <div className="flex justify-end gap-1">
                      <Button variant="ghost" size="icon" aria-label={`Edit ${g.name}`} onClick={() => setEditing(g)}>
                        <i className="bi bi-pencil" aria-hidden />
                      </Button>
                      <Button variant="ghost" size="icon" aria-label={`Delete ${g.name}`} onClick={() => setRemoving(g)}>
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

      <GroupDialog group={editing} onClose={() => setEditing(null)} onSaved={() => qc.invalidateQueries({ queryKey: ["groups"] })} />
      <ConfirmDialog
        open={!!removing}
        onOpenChange={(o) => !o && setRemoving(null)}
        title={`Delete the group "${removing?.name}"?`}
        body={`The ${formatNumber(removing?.member_count ?? 0)} contacts in it are not deleted; they are only removed from this group.`}
        confirmLabel="Delete group"
        onConfirm={async () => {
          await groupsService.remove(removing!.id);
          qc.invalidateQueries({ queryKey: ["groups"] });
          toast.success("Group deleted.");
        }}
      />
    </div>
  );
}

function GroupDialog({ group, onClose, onSaved }: { group: Group | "new" | null; onClose: () => void; onSaved: () => void }) {
  const isNew = group === "new";
  const current = group && group !== "new" ? group : null;
  const [name, setName] = useState("");
  const [description, setDescription] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [lastGroup, setLastGroup] = useState<typeof group>(null);

  if (group !== lastGroup) {
    setLastGroup(group);
    setName(current?.name ?? "");
    setDescription(current?.description ?? "");
    setError(null);
  }

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    try {
      if (current) await groupsService.update(current.id, { name: name.trim(), description: description || null });
      else await groupsService.create({ name: name.trim(), description: description || null });
      toast.success(current ? "Group saved." : "Group created.");
      onSaved();
      onClose();
    } catch (err) {
      setError(err instanceof ApiError ? (err.errors.name?.[0] ?? err.message) : errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open={!!group} onOpenChange={(o) => !o && onClose()}>
      <DialogContent title={isNew ? "New group" : "Edit group"}>
        <form onSubmit={save} className="space-y-3" noValidate>
          <Field id="g-name" label="Name" error={error ?? undefined}>
            <Input id="g-name" value={name} onChange={(e) => setName(e.target.value)} maxLength={120} autoFocus aria-invalid={!!error} />
          </Field>
          <Field id="g-desc" label="Description" hint="Optional">
            <Textarea id="g-desc" value={description} onChange={(e) => setDescription(e.target.value)} maxLength={1000} />
          </Field>
          <DialogFooter>
            <Button type="button" variant="secondary" onClick={onClose}>
              Cancel
            </Button>
            <Button type="submit" disabled={busy || !name.trim()}>
              {busy ? "Saving…" : isNew ? "Create group" : "Save group"}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
