"use client";

import { useState } from "react";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogFooter } from "@/components/ui/dialog";
import { Field } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { ApiError } from "@/lib/api";
import { contactsService } from "@/services/contacts";

/** Downloads that contain phone numbers need the password again (checked by the server, valid 10 minutes) and are audit-logged. */
export function PasswordExportDialog({ open, onOpenChange, title, description, url }: { open: boolean; onOpenChange: (o: boolean) => void; title: string; description: string; url: string }) {
  const [password, setPassword] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      await contactsService.confirmPassword(password);
      window.location.assign(url);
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
      <DialogContent title={title} description={description}>
        <form onSubmit={submit} className="space-y-3">
          <Field id="pe-password" label="Confirm your password" error={error ?? undefined}>
            <Input id="pe-password" type="password" autoComplete="current-password" autoFocus value={password} onChange={(e) => setPassword(e.target.value)} aria-invalid={!!error} />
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
