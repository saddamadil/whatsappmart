"use client";

import { keepPreviousData, useQuery, useQueryClient } from "@tanstack/react-query";
import Link from "next/link";
import { useParams, useRouter } from "next/navigation";
import { useState } from "react";
import { toast } from "sonner";
import { AudienceBreakdown } from "@/components/segments/audience-breakdown";
import { SampleTable } from "@/components/segments/sample-table";
import { cleanGroup, countRules, RuleBuilder } from "@/components/segments/rule-builder";
import { Button } from "@/components/ui/button";
import { Field, Textarea } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { Panel, PanelHeader } from "@/components/ui/panel";
import { Skeleton } from "@/components/ui/skeleton";
import { ApiError } from "@/lib/api";
import { errorMessage } from "@/lib/errors";
import { useDebounced } from "@/lib/use-debounced";
import { segmentsService } from "@/services/campaigns";
import type { RuleGroup, Segment } from "@/types/campaigns";

export function SegmentEditor() {
  const { id } = useParams<{ id: string }>();
  const isNew = id === "new";
  const segmentId = isNew ? undefined : Number(id);
  const meta = useQuery({ queryKey: ["segment-fields"], queryFn: segmentsService.fields });
  const existing = useQuery({ queryKey: ["segment", segmentId], queryFn: () => segmentsService.get(segmentId!), enabled: !isNew });

  if (meta.isError || existing.isError) {
    return (
      <Panel className="p-5">
        <p className="font-semibold">Couldn&apos;t load this segment.</p>
        <p className="mt-1 text-sm text-muted">{errorMessage(meta.error ?? existing.error)}</p>
      </Panel>
    );
  }
  if (!meta.data || (!isNew && !existing.data)) return <Skeleton className="h-96" />;

  return <Editor key={existing.data?.id ?? "new"} segment={existing.data ?? null} meta={meta.data} />;
}

function Editor({ segment, meta }: { segment: Segment | null; meta: NonNullable<Awaited<ReturnType<typeof segmentsService.fields>>> }) {
  const router = useRouter();
  const qc = useQueryClient();
  const [name, setName] = useState(segment?.name ?? "");
  const [description, setDescription] = useState(segment?.description ?? "");
  const [rules, setRules] = useState<RuleGroup>(segment?.definition ?? { match: "all", rules: [{ field: "", op: "" }] });
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [busy, setBusy] = useState(false);

  const cleaned = cleanGroup(rules);
  const debounced = useDebounced(JSON.stringify(cleaned), 450);
  const preview = useQuery({
    queryKey: ["segment-preview", debounced, segment?.id],
    queryFn: () => segmentsService.preview(JSON.parse(debounced) as RuleGroup, segment?.id),
    enabled: countRules(JSON.parse(debounced)) > 0,
    placeholderData: keepPreviousData,
    retry: false,
  });
  const ruleErrors = preview.error instanceof ApiError ? preview.error.errors.definition : undefined;

  const save = async () => {
    setBusy(true);
    setErrors({});
    try {
      const body = { name: name.trim(), description: description || null, definition: cleaned };
      const saved = segment ? await segmentsService.update(segment.id, body) : await segmentsService.create(body);
      qc.invalidateQueries({ queryKey: ["segments"] });
      qc.invalidateQueries({ queryKey: ["segment", saved.id] });
      toast.success(segment ? "Segment saved." : "Segment created.");
      if (!segment) router.replace(`/segments/${saved.id}`);
    } catch (e) {
      if (e instanceof ApiError && Object.keys(e.errors).length) setErrors(e.errors);
      else toast.error(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="space-y-4">
      <Link href="/segments" className="inline-flex items-center gap-1 text-[13px] text-muted hover:text-ink">
        <i className="bi bi-arrow-left" aria-hidden /> Segments
      </Link>
      <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_340px]">
        <div className="space-y-4">
          <Panel>
            <div className="grid gap-3 p-4 sm:grid-cols-2">
              <Field id="seg-name" label="Name" error={errors.name?.[0]}>
                <Input id="seg-name" value={name} onChange={(e) => setName(e.target.value)} maxLength={120} placeholder="Opted-in retail buyers, Texas" aria-invalid={!!errors.name} />
              </Field>
              <Field id="seg-desc" label="Description" hint="Optional">
                <Textarea id="seg-desc" value={description} onChange={(e) => setDescription(e.target.value)} maxLength={1000} className="min-h-9 h-9" />
              </Field>
            </div>
          </Panel>
          <Panel>
            <PanelHeader title="Rules" description="Contacts must match these rules. Consent and suppression are checked separately and can't be turned off here." />
            <div className="p-4">
              <RuleBuilder value={rules} onChange={setRules} meta={meta} />
              {(errors.definition ?? ruleErrors)?.length ? (
                <ul className="mt-3 space-y-1 rounded-[var(--radius-control)] bg-danger-soft p-3 text-[13px] text-danger">
                  {(errors.definition ?? ruleErrors)!.map((m) => (
                    <li key={m}>{m}</li>
                  ))}
                </ul>
              ) : null}
            </div>
          </Panel>
          <div className="flex justify-end gap-2">
            <Button variant="secondary" asChild>
              <Link href="/segments">Cancel</Link>
            </Button>
            <Button onClick={save} disabled={busy || !name.trim() || countRules(cleaned) === 0}>
              {busy ? "Saving…" : segment ? "Save segment" : "Create segment"}
            </Button>
          </div>
        </div>

        <div className="space-y-4">
          <Panel className="lg:sticky lg:top-4">
            <PanelHeader title="Preview" description={preview.isFetching ? "Counting…" : "Updates as you edit"} />
            <div className="space-y-4 p-4">
              {countRules(cleaned) === 0 ? (
                <p className="text-[13px] text-muted">Add a rule to see how many contacts match.</p>
              ) : (
                <>
                  <AudienceBreakdown data={ruleErrors ? null : preview.data} loading={preview.isFetching} />
                  {preview.data && !ruleErrors ? <SampleTable rows={preview.data.sample} labels={preview.data.reason_labels} /> : null}
                </>
              )}
            </div>
          </Panel>
        </div>
      </div>
    </div>
  );
}

