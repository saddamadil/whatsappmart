"use client";

import { useState } from "react";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogFooter } from "@/components/ui/dialog";
import { Field } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { ApiError } from "@/lib/api";
import { formatNumber } from "@/lib/utils";
import { contactsService } from "@/services/contacts";
import type { ContactFilters } from "@/types/contacts";

/** Exports need the password again (checked by the server, valid 10 minutes), and are audit-logged. */
export function ExportDialog({ open, onOpenChange, filters, total }: { open: boolean; onOpenChange: (o: boolean) => void; filters: ContactFilters; total: number }) {
  const [password, setPassword] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const filtered = Object.values(filters).some(Boolean);

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      await contactsService.confirmPassword(password);
      window.location.assign(contactsService.exportUrl(filters));
      setPassword("");
      onOpenChange(false);
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Couldn't confirm your password.");
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent
        title="Export contacts"
        description={`${formatNumber(total)} ${filtered ? "contacts matching the current filters" : "contacts"} will be downloaded as a CSV file. Exports are recorded in the audit log.`}
      >
        <form onSubmit={submit} className="space-y-3">
          <Field id="export-password" label="Confirm your password" error={error ?? undefined}>
            <Input id="export-password" type="password" autoComplete="current-password" autoFocus value={password} onChange={(e) => setPassword(e.target.value)} aria-invalid={!!error} />
          </Field>
          <DialogFooter>
            <Button type="button" variant="secondary" onClick={() => onOpenChange(false)}>
              Cancel
            </Button>
            <Button type="submit" disabled={busy || !password}>
              <i className="bi bi-download" aria-hidden /> {busy ? "Checking…" : "Download CSV"}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
