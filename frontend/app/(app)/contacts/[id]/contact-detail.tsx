"use client";

import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import Link from "next/link";
import { useParams, useRouter } from "next/navigation";
import { useEffect, useState } from "react";
import { Controller, useForm } from "react-hook-form";
import { toast } from "sonner";
import { ConsentBadge, StatusBadge, TagChip } from "@/components/contacts/badges";
import { CountrySelect } from "@/components/contacts/country-select";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { ConfirmDialog } from "@/components/ui/confirm";
import { Field, Select, Textarea } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { Panel, PanelHeader } from "@/components/ui/panel";
import { Skeleton } from "@/components/ui/skeleton";
import { ApiError } from "@/lib/api";
import { countryName } from "@/lib/countries";
import { errorMessage } from "@/lib/errors";
import { formatDateTime } from "@/lib/utils";
import { contactsService, customFieldsService, groupsService, tagsService } from "@/services/contacts";
import type { ContactDetail, CustomField } from "@/types/contacts";

export function ContactDetailView() {
  const { id } = useParams<{ id: string }>();
  const contactId = Number(id);
  const qc = useQueryClient();
  const router = useRouter();
  const contact = useQuery({ queryKey: ["contact", contactId], queryFn: () => contactsService.get(contactId) });
  const [confirm, setConfirm] = useState<"archive" | "delete" | null>(null);

  const save = useMutation({
    mutationFn: (body: Record<string, unknown>) => contactsService.update(contactId, body),
    onSuccess: (c) => {
      qc.setQueryData(["contact", contactId], c);
      qc.invalidateQueries({ queryKey: ["contacts"] });
    },
  });

  if (contact.isPending) return <Skeleton className="h-64 w-full" />;
  if (contact.isError) {
    return (
      <Panel className="p-5 text-sm">
        {contact.error instanceof ApiError && contact.error.status === 404 ? "This contact doesn't exist." : errorMessage(contact.error)}{" "}
        <Link href="/contacts" className="font-medium text-accent hover:underline">
          Back to contacts
        </Link>
      </Panel>
    );
  }
  const c = contact.data;

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <Link href="/contacts" className="text-[13px] text-muted hover:text-ink">
            <i className="bi bi-arrow-left" aria-hidden /> Contacts
          </Link>
          <h2 className="mt-1 flex flex-wrap items-center gap-2 text-lg font-semibold">
            {c.name || "No name"}
            <StatusBadge status={c.status} />
            <ConsentBadge status={c.consent_status} suppressed={c.suppressed} />
          </h2>
          <p className="tabular flex flex-wrap gap-x-4 gap-y-0.5 text-sm text-muted">
            <span>{c.phone}</span>
            <span>{countryName(c.country)}</span>
            <span>
              Added {formatDateTime(c.created_at)}
              {c.import_id ? (
                <>
                  {" "}
                  from{" "}
                  <Link href={`/contacts/imports/${c.import_id}`} className="text-accent hover:underline">
                    import #{c.import_id}
                  </Link>
                </>
              ) : null}
            </span>
          </p>
        </div>
        <div className="flex gap-2">
          {c.status === "archived" ? (
            <Button variant="secondary" onClick={() => save.mutate({ status: "active" }, { onSuccess: () => toast.success("Contact restored.") })}>
              <i className="bi bi-arrow-counterclockwise" aria-hidden /> Restore
            </Button>
          ) : (
            <Button variant="secondary" onClick={() => setConfirm("archive")}>
              <i className="bi bi-archive" aria-hidden /> Archive
            </Button>
          )}
          <Button variant="ghost" onClick={() => setConfirm("delete")} aria-label="Delete permanently">
            <i className="bi bi-trash3" aria-hidden />
          </Button>
        </div>
      </div>

      <div className="grid gap-4 lg:grid-cols-[1.25fr_1fr]">
        <div className="space-y-4">
          <DetailsForm contact={c} onSave={(body) => save.mutateAsync(body)} />
          <Membership contact={c} onSave={(body) => save.mutateAsync(body)} />
        </div>
        <ConsentPanel key={c.consent_status} contact={c} onRecorded={() => qc.invalidateQueries({ queryKey: ["contact", contactId] })} />
      </div>

      <ConfirmDialog
        open={confirm === "archive"}
        onOpenChange={(o) => !o && setConfirm(null)}
        title="Archive this contact?"
        body="Archived contacts are hidden from lists and never included in campaigns. History is kept and you can restore them."
        confirmLabel="Archive"
        onConfirm={async () => {
          const r = await contactsService.archive(contactId);
          qc.setQueryData(["contact", contactId], r);
          qc.invalidateQueries({ queryKey: ["contacts"] });
          toast.success("Contact archived.");
        }}
      />
      <ConfirmDialog
        open={confirm === "delete"}
        onOpenChange={(o) => !o && setConfirm(null)}
        title="Delete this contact permanently?"
        body="This removes the contact, their consent history, groups, tags and custom values. It is refused if they have campaign or message history; archive them instead."
        confirmLabel="Delete permanently"
        onConfirm={async () => {
          try {
            await contactsService.destroy(contactId);
            qc.invalidateQueries({ queryKey: ["contacts"] });
            toast.success("Contact deleted.");
            router.replace("/contacts");
          } catch (e) {
            toast.error(errorMessage(e));
          }
        }}
      />
    </div>
  );
}

const DETAIL_FIELDS: { key: keyof ContactDetail; label: string; type?: string }[] = [
  { key: "name", label: "Name" },
  { key: "email", label: "Email", type: "email" },
  { key: "company", label: "Company" },
  { key: "industry", label: "Industry" },
  { key: "product_interest", label: "Product interest" },
  { key: "city", label: "City" },
  { key: "state", label: "State or region" },
  { key: "source", label: "Source" },
];

function DetailsForm({ contact, onSave }: { contact: ContactDetail; onSave: (b: Record<string, unknown>) => Promise<unknown> }) {
  const fields = useQuery({ queryKey: ["custom-fields"], queryFn: customFieldsService.list });
  const defaults = () => ({
    ...Object.fromEntries(DETAIL_FIELDS.map((f) => [f.key, (contact[f.key] as string | null) ?? ""])),
    country: contact.country ?? "",
    custom: { ...contact.custom_fields },
  });
  const { register, control, handleSubmit, reset, setError, formState } = useForm<Record<string, unknown>>({ defaultValues: defaults() });
  const [busy, setBusy] = useState(false);
  useEffect(() => reset(defaults()), [contact.updated_at]); // eslint-disable-line react-hooks/exhaustive-deps

  const submit = handleSubmit(async (v) => {
    setBusy(true);
    const body: Record<string, unknown> = {};
    for (const f of DETAIL_FIELDS) body[f.key] = (v[f.key] as string) || null;
    body.country = (v.country as string) || null;
    body.custom_fields = v.custom;
    try {
      await onSave(body);
      toast.success("Changes saved.");
    } catch (e) {
      if (e instanceof ApiError) {
        for (const [k, m] of Object.entries(e.errors)) setError(k.replace("custom_fields.", "custom."), { message: m[0] });
      }
      toast.error(errorMessage(e));
    } finally {
      setBusy(false);
    }
  });

  return (
    <Panel>
      <PanelHeader title="Details" />
      <form onSubmit={submit} className="space-y-3 p-4" noValidate>
        <div className="grid gap-3 sm:grid-cols-2">
          {DETAIL_FIELDS.map((f) => (
            <Field key={f.key} id={`f-${f.key}`} label={f.label} error={formState.errors[f.key]?.message as string | undefined}>
              <Input id={`f-${f.key}`} type={f.type ?? "text"} {...register(f.key)} />
            </Field>
          ))}
          <Field id="f-country" label="Country">
            <Controller
              control={control}
              name="country"
              render={({ field }) => <CountrySelect id="f-country" value={(field.value as string) ?? ""} onChange={field.onChange} emptyLabel="Not set" />}
            />
          </Field>
        </div>

        {fields.data && fields.data.length > 0 ? (
          <div className="border-t border-line pt-3">
            <p className="mb-2 text-[13px] font-medium text-ink-soft">Custom fields</p>
            <div className="grid gap-3 sm:grid-cols-2">
              {fields.data.map((f) => (
                <CustomInput key={f.id} field={f} register={register} error={(formState.errors.custom as Record<string, { message?: string }> | undefined)?.[f.field_key]?.message} />
              ))}
            </div>
          </div>
        ) : null}

        <div className="flex justify-end gap-2 pt-1">
          <Button type="button" variant="ghost" disabled={!formState.isDirty} onClick={() => reset(defaults())}>
            Discard
          </Button>
          <Button type="submit" disabled={busy || !formState.isDirty}>
            {busy ? "Saving…" : "Save changes"}
          </Button>
        </div>
      </form>
    </Panel>
  );
}

function CustomInput({ field, register, error }: { field: CustomField; register: ReturnType<typeof useForm<Record<string, unknown>>>["register"]; error?: string }) {
  const id = `cf-${field.field_key}`;
  const name = `custom.${field.field_key}`;
  return (
    <Field id={id} label={field.field_label} error={error}>
      {field.field_type === "select" ? (
        <Select id={id} {...register(name)}>
          <option value="">Not set</option>
          {field.options.map((o) => (
            <option key={o}>{o}</option>
          ))}
        </Select>
      ) : field.field_type === "boolean" ? (
        <Select id={id} {...register(name)}>
          <option value="">Not set</option>
          <option value="1">Yes</option>
          <option value="0">No</option>
        </Select>
      ) : (
        <Input id={id} type={field.field_type === "number" ? "number" : field.field_type === "date" ? "date" : "text"} {...register(name)} />
      )}
    </Field>
  );
}

function Membership({ contact, onSave }: { contact: ContactDetail; onSave: (b: Record<string, unknown>) => Promise<unknown> }) {
  const groups = useQuery({ queryKey: ["groups"], queryFn: groupsService.list });
  const tags = useQuery({ queryKey: ["tags"], queryFn: tagsService.list });
  const groupIds = (contact.groups ?? []).map((g) => g.id);
  const tagIds = (contact.tags ?? []).map((t) => t.id);
  const run = (body: Record<string, unknown>) => onSave(body).catch((e) => toast.error(errorMessage(e)));

  return (
    <Panel>
      <PanelHeader title="Groups and tags" />
      <div className="space-y-4 p-4">
        <div>
          <p className="mb-1.5 text-[13px] font-medium text-ink-soft">Groups</p>
          <div className="flex flex-wrap items-center gap-1.5">
            {(contact.groups ?? []).map((g) => (
              <span key={g.id} className="inline-flex items-center gap-1 rounded-md border border-line bg-canvas px-2 py-0.5 text-[13px]">
                {g.name}
                <button aria-label={`Remove from ${g.name}`} className="text-muted hover:text-danger" onClick={() => run({ group_ids: groupIds.filter((x) => x !== g.id) })}>
                  <i className="bi bi-x" aria-hidden />
                </button>
              </span>
            ))}
            <AddSelect
              label="Add to group"
              options={(groups.data ?? []).filter((g) => !groupIds.includes(g.id)).map((g) => [g.id, g.name])}
              onPick={(id) => run({ group_ids: [...groupIds, id] })}
            />
          </div>
        </div>
        <div>
          <p className="mb-1.5 text-[13px] font-medium text-ink-soft">Tags</p>
          <div className="flex flex-wrap items-center gap-1.5">
            {(contact.tags ?? []).map((t) => (
              <span key={t.id} className="inline-flex items-center gap-0.5">
                <TagChip name={t.name} color={t.color} />
                <button aria-label={`Remove tag ${t.name}`} className="text-muted hover:text-danger" onClick={() => run({ tag_ids: tagIds.filter((x) => x !== t.id) })}>
                  <i className="bi bi-x" aria-hidden />
                </button>
              </span>
            ))}
            <AddSelect label="Add tag" options={(tags.data ?? []).filter((t) => !tagIds.includes(t.id)).map((t) => [t.id, t.name])} onPick={(id) => run({ tag_ids: [...tagIds, id] })} />
          </div>
        </div>
      </div>
    </Panel>
  );
}

function AddSelect({ label, options, onPick }: { label: string; options: [number, string][]; onPick: (id: number) => void }) {
  if (options.length === 0) return null;
  return (
    <select aria-label={label} value="" onChange={(e) => e.target.value && onPick(Number(e.target.value))} className="h-7 rounded-md border border-dashed border-line-strong bg-surface px-2 text-[13px] text-muted hover:text-ink">
      <option value="">+ {label}</option>
      {options.map(([id, name]) => (
        <option key={id} value={id}>
          {name}
        </option>
      ))}
    </select>
  );
}

const SOURCES = [
  ["web_form", "Website form"],
  ["whatsapp_message", "WhatsApp message"],
  ["in_store", "In store / paper form"],
  ["phone_call", "Phone call (recorded)"],
  ["email", "Email reply"],
  ["manual", "Other"],
] as const;

function ConsentPanel({ contact, onRecorded }: { contact: ContactDetail; onRecorded: () => void }) {
  const [status, setStatus] = useState<"opted_in" | "opted_out">(contact.consent_status === "opted_in" ? "opted_out" : "opted_in");
  const [source, setSource] = useState<string>("web_form");
  const [text, setText] = useState("");
  const [evidence, setEvidence] = useState("");
  const [capturedAt, setCapturedAt] = useState("");
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [busy, setBusy] = useState(false);

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setErrors({});
    try {
      await contactsService.recordConsent(contact.id, {
        status,
        source,
        text: text || undefined,
        evidence: evidence || undefined,
        captured_at: capturedAt ? new Date(capturedAt).toISOString() : undefined,
      });
      toast.success(status === "opted_in" ? "Opt-in recorded." : "Opt-out recorded. The number is now suppressed.");
      setText("");
      setEvidence("");
      setCapturedAt("");
      onRecorded();
    } catch (err) {
      if (err instanceof ApiError) setErrors(err.errors);
      toast.error(errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Panel className="self-start">
      <PanelHeader title="Consent" description="Only contacts who opted in, and are not suppressed, can receive campaigns." />
      <div className="space-y-4 p-4">
        <div className="flex items-center justify-between rounded-md bg-canvas px-3 py-2.5">
          <span className="text-sm text-ink-soft">Current status</span>
          <ConsentBadge status={contact.consent_status} suppressed={contact.suppressed} />
        </div>
        {contact.suppression ? (
          <p className="rounded-md bg-danger-soft px-3 py-2 text-[13px] text-danger">
            Suppressed ({contact.suppression.reason.replace("_", " ")}) since {formatDateTime(contact.suppression.suppressed_at)}. This number is excluded from every campaign.
          </p>
        ) : null}

        <form onSubmit={submit} className="space-y-3 border-t border-line pt-4" noValidate>
          <p className="text-[13px] font-medium text-ink-soft">Record a consent change</p>
          <div role="radiogroup" aria-label="Consent decision" className="grid grid-cols-2 gap-2">
            {(["opted_in", "opted_out"] as const).map((s) => (
              <label key={s} className={`flex cursor-pointer items-center gap-2 rounded-md border px-3 py-2 text-sm ${status === s ? "border-ink bg-canvas font-medium" : "border-line-strong"}`}>
                <input type="radio" name="consent" className="accent-[var(--accent)]" checked={status === s} onChange={() => setStatus(s)} />
                {s === "opted_in" ? "Opted in" : "Opted out"}
              </label>
            ))}
          </div>
          <Field id="c-source" label="How was it given?">
            <Select id="c-source" value={source} onChange={(e) => setSource(e.target.value)}>
              {SOURCES.map(([v, l]) => (
                <option key={v} value={v}>
                  {l}
                </option>
              ))}
            </Select>
          </Field>
          {status === "opted_in" ? (
            <>
              <Field id="c-text" label="Wording they agreed to" error={errors.text?.[0]}>
                <Textarea id="c-text" value={text} onChange={(e) => setText(e.target.value)} placeholder="Yes, send me offers and updates on WhatsApp." aria-invalid={!!errors.text} />
              </Field>
              <Field id="c-evidence" label="Where the proof is kept" hint="Form submission ID, message ID or file name" error={errors.evidence?.[0]}>
                <Input id="c-evidence" value={evidence} onChange={(e) => setEvidence(e.target.value)} aria-invalid={!!errors.evidence} />
              </Field>
            </>
          ) : null}
          <Field id="c-date" label="When" hint="Leave empty for now">
            <Input id="c-date" type="datetime-local" value={capturedAt} onChange={(e) => setCapturedAt(e.target.value)} />
          </Field>
          <Button type="submit" variant={status === "opted_out" ? "danger" : "primary"} className="w-full" disabled={busy}>
            {busy ? "Saving…" : status === "opted_in" ? "Record opt-in" : "Record opt-out"}
          </Button>
        </form>

        <div className="border-t border-line pt-4">
          <p className="mb-2 text-[13px] font-medium text-ink-soft">History</p>
          {contact.consents.length === 0 ? (
            <p className="text-[13px] text-muted">No consent recorded. Imports never add consent.</p>
          ) : (
            <ol className="space-y-3">
              {contact.consents.map((r) => (
                <li key={r.id} className="border-l-2 border-line pl-3 text-[13px]">
                  <div className="flex flex-wrap items-center gap-2">
                    <Badge tone={r.status === "opted_in" ? "success" : "danger"}>{r.status === "opted_in" ? "Opted in" : "Opted out"}</Badge>
                    <span className="text-muted">{formatDateTime(r.captured_at)}</span>
                    {r.revoked_at ? <span className="text-2xs text-muted">(superseded {formatDateTime(r.revoked_at)})</span> : null}
                  </div>
                  <p className="mt-1 text-ink-soft">via {r.source.replaceAll("_", " ")}</p>
                  {r.text ? <p className="mt-0.5 text-muted">&ldquo;{r.text}&rdquo;</p> : null}
                  {r.evidence ? <p className="mt-0.5 text-muted">Proof: {r.evidence}</p> : null}
                </li>
              ))}
            </ol>
          )}
        </div>
      </div>
    </Panel>
  );
}
