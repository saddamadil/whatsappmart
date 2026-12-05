"use client";

import { useQuery, useQueryClient } from "@tanstack/react-query";
import { useState } from "react";
import { toast } from "sonner";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { ConfirmDialog } from "@/components/ui/confirm";
import { Field, Select } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { Panel, PanelHeader } from "@/components/ui/panel";
import { EmptyRow, Table, Td, Th } from "@/components/ui/table";
import { ApiError } from "@/lib/api";
import { errorMessage } from "@/lib/errors";
import { customFieldsService } from "@/services/contacts";
import type { CustomField, CustomFieldType } from "@/types/contacts";

const TYPES: Record<CustomFieldType, string> = { text: "Text", number: "Number", date: "Date", boolean: "Yes / no", select: "List of options" };

const toKey = (label: string) =>
  label
    .toLowerCase()
    .normalize("NFKD")
    .replace(/[^a-z0-9]+/g, "_")
    .replace(/^_+|_+$/g, "")
    .replace(/^(\d)/, "f_$1")
    .slice(0, 64);

export function FieldsView() {
  const qc = useQueryClient();
  const fields = useQuery({ queryKey: ["custom-fields"], queryFn: customFieldsService.list });
  const [label, setLabel] = useState("");
  const [key, setKey] = useState("");
  const [keyTouched, setKeyTouched] = useState(false);
  const [type, setType] = useState<CustomFieldType>("text");
  const [options, setOptions] = useState("");
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [busy, setBusy] = useState(false);
  const [removing, setRemoving] = useState<CustomField | null>(null);

  const create = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setErrors({});
    try {
      await customFieldsService.create({
        field_label: label.trim(),
        field_key: key,
        field_type: type,
        options: type === "select" ? options.split("\n").map((o) => o.trim()).filter(Boolean) : undefined,
      });
      setLabel("");
      setKey("");
      setKeyTouched(false);
      setOptions("");
      qc.invalidateQueries({ queryKey: ["custom-fields"] });
      toast.success("Field added.");
    } catch (err) {
      if (err instanceof ApiError) setErrors(err.errors);
      toast.error(errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="grid gap-4 lg:grid-cols-[1fr_340px]">
      <Panel className="overflow-hidden">
        <PanelHeader title="Custom fields" description="Extra details you store on contacts. Use them in segments and, later, as template variables." />
        <Table>
          <thead>
            <tr>
              <Th>Label</Th>
              <Th>Key</Th>
              <Th>Type</Th>
              <Th className="w-10" />
            </tr>
          </thead>
          <tbody>
            {fields.data?.length === 0 ? (
              <EmptyRow colSpan={4}>No custom fields yet.</EmptyRow>
            ) : (
              fields.data?.map((f) => (
                <tr key={f.id}>
                  <Td className="font-medium text-ink">{f.field_label}</Td>
                  <Td>
                    <code className="rounded bg-canvas px-1.5 py-0.5 text-[12px]">{f.field_key}</code>
                  </Td>
                  <Td>
                    {TYPES[f.field_type]}
                    {f.field_type === "select" ? <Badge className="ml-2">{f.options.length} options</Badge> : null}
                  </Td>
                  <Td>
                    <Button variant="ghost" size="icon" aria-label={`Delete ${f.field_label}`} onClick={() => setRemoving(f)}>
                      <i className="bi bi-trash3" aria-hidden />
                    </Button>
                  </Td>
                </tr>
              ))
            )}
          </tbody>
        </Table>
      </Panel>

      <Panel className="self-start">
        <PanelHeader title="Add a field" />
        <form onSubmit={create} className="space-y-3 p-4" noValidate>
          <Field id="cf-label" label="Label" error={errors.field_label?.[0]}>
            <Input
              id="cf-label"
              value={label}
              onChange={(e) => {
                setLabel(e.target.value);
                if (!keyTouched) setKey(toKey(e.target.value));
              }}
              placeholder="e.g. Last order date"
            />
          </Field>
          <Field id="cf-key" label="Key" hint="Lowercase, used in imports and templates. Can't be changed later." error={errors.field_key?.[0]}>
            <Input id="cf-key" value={key} onChange={(e) => { setKey(e.target.value); setKeyTouched(true); }} aria-invalid={!!errors.field_key} />
          </Field>
          <Field id="cf-type" label="Type" hint="Can't be changed later.">
            <Select id="cf-type" value={type} onChange={(e) => setType(e.target.value as CustomFieldType)}>
              {Object.entries(TYPES).map(([v, l]) => (
                <option key={v} value={v}>
                  {l}
                </option>
              ))}
            </Select>
          </Field>
          {type === "select" ? (
            <Field id="cf-options" label="Options, one per line" error={errors.options?.[0]}>
              <textarea id="cf-options" value={options} onChange={(e) => setOptions(e.target.value)} className="min-h-24 w-full rounded-[var(--radius-control)] border border-line-strong px-3 py-2 text-sm" />
            </Field>
          ) : null}
          <Button type="submit" className="w-full" disabled={busy || !label.trim() || !key}>
            Add field
          </Button>
        </form>
      </Panel>

      <ConfirmDialog
        open={!!removing}
        onOpenChange={(o) => !o && setRemoving(null)}
        title={`Delete "${removing?.field_label}"?`}
        body="Every contact's value for this field is deleted too. This can't be undone."
        confirmLabel="Delete field"
        onConfirm={async () => {
          await customFieldsService.remove(removing!.id);
          qc.invalidateQueries({ queryKey: ["custom-fields"] });
        }}
      />
    </div>
  );
}
