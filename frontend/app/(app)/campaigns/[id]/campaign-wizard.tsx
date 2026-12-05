"use client";

import { keepPreviousData, useQuery, useQueryClient } from "@tanstack/react-query";
import { useRouter } from "next/navigation";
import { useEffect, useMemo, useState } from "react";
import { toast } from "sonner";
import { CampaignStatusBadge } from "@/components/campaigns/status";
import { AudienceBreakdown } from "@/components/segments/audience-breakdown";
import { ChipPicker, cleanGroup, countRules, emptyGroup, RuleBuilder } from "@/components/segments/rule-builder";
import { SampleTable } from "@/components/segments/sample-table";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { ConfirmDialog } from "@/components/ui/confirm";
import { Field, Select } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { Panel, PanelHeader } from "@/components/ui/panel";
import { Skeleton } from "@/components/ui/skeleton";
import { TemplatePreview } from "@/components/whatsapp/template-preview";
import { ApiError } from "@/lib/api";
import { errorMessage } from "@/lib/errors";
import { useDebounced } from "@/lib/use-debounced";
import { cn, formatNumber } from "@/lib/utils";
import { campaignsService, segmentsService } from "@/services/campaigns";
import type { Audience, CampaignDetail, CampaignOptions, CampaignTemplate, Mapping, MappingEntry, RuleGroup } from "@/types/campaigns";
import { ReviewStep } from "./review-step";

const STEPS = ["Audience", "Template", "Personalization", "Review and launch"] as const;

export function CampaignWizard({ campaign }: { campaign: CampaignDetail }) {
  const qc = useQueryClient();
  const router = useRouter();
  const options = useQuery({ queryKey: ["campaign-options"], queryFn: campaignsService.options });
  const [step, setStep] = useState(campaign.status === "READY_FOR_REVIEW" ? 3 : 0);
  const [name, setName] = useState(campaign.name);
  const [audience, setAudience] = useState<Audience>({
    segment_id: campaign.audience.segment_id ?? null,
    group_ids: campaign.audience.group_ids ?? [],
    rules: campaign.audience.rules ?? null,
  });
  const [templateId, setTemplateId] = useState<number | null>(campaign.template_id);
  const [mapping, setMapping] = useState<Mapping>(Array.isArray(campaign.variable_mapping) ? {} : (campaign.variable_mapping ?? {}));
  const [mediaLink, setMediaLink] = useState(campaign.media?.link ?? "");
  const [saving, setSaving] = useState(false);
  const [removing, setRemoving] = useState(false);

  const template = options.data?.templates.find((t) => t.id === templateId) ?? null;
  const cleanAudience = (): Audience => ({ ...audience, rules: audience.rules && countRules(cleanGroup(audience.rules)) ? cleanGroup(audience.rules) : null });

  const persist = async (): Promise<CampaignDetail | null> => {
    setSaving(true);
    try {
      const saved = await campaignsService.update(campaign.id, {
        name: name.trim() || campaign.name,
        audience: cleanAudience(),
        template_id: templateId,
        variable_mapping: mapping,
        media: mediaLink ? { link: mediaLink.trim() } : null,
      });
      qc.setQueryData(["campaign", campaign.id], saved);
      return saved;
    } catch (e) {
      toast.error(errorMessage(e));
      return null;
    } finally {
      setSaving(false);
    }
  };
  const go = async (to: number) => {
    if (await persist()) setStep(to);
  };

  const canContinue = [
    !!audience.segment_id || audience.group_ids.length > 0 || countRules(audience.rules) > 0,
    !!templateId,
    true,
    false,
  ][step];

  return (
    <div className="space-y-4">
      <Panel>
        <div className="flex flex-wrap items-center gap-3 px-4 py-3">
          <Input
            aria-label="Campaign name"
            value={name}
            onChange={(e) => setName(e.target.value)}
            onBlur={() => name.trim() && name.trim() !== campaign.name && persist()}
            maxLength={190}
            className="h-9 max-w-md flex-1 text-[15px] font-semibold"
          />
          <CampaignStatusBadge status={campaign.status} />
          <Button variant="ghost" size="sm" className="ml-auto" onClick={() => setRemoving(true)}>
            <i className="bi bi-trash3" aria-hidden /> Delete draft
          </Button>
        </div>
        <ol className="grid grid-cols-2 border-t border-line sm:grid-cols-4">
          {STEPS.map((label, i) => (
            <li key={label}>
              <button
                type="button"
                onClick={() => i < step && go(i)}
                disabled={i > step}
                aria-current={i === step ? "step" : undefined}
                className={cn(
                  "flex w-full items-center gap-2 border-b-2 px-4 py-2.5 text-left text-[13px] font-medium",
                  i === step ? "border-accent text-ink" : i < step ? "border-transparent text-ink-soft hover:text-ink" : "border-transparent text-muted",
                )}
              >
                <span
                  className={cn(
                    "grid size-5 shrink-0 place-items-center rounded-full text-2xs",
                    i < step ? "bg-accent text-white" : i === step ? "bg-ink text-white" : "bg-canvas text-muted ring-1 ring-line",
                  )}
                >
                  {i < step ? <i className="bi bi-check" aria-hidden /> : i + 1}
                </span>
                {label}
              </button>
            </li>
          ))}
        </ol>
      </Panel>

      {options.isPending ? (
        <Skeleton className="h-80" />
      ) : options.isError ? (
        <Panel className="p-5 text-sm">{errorMessage(options.error)}</Panel>
      ) : step === 0 ? (
        <AudienceStep campaignId={campaign.id} audience={audience} onChange={setAudience} options={options.data} />
      ) : step === 1 ? (
        <TemplateStep
          templates={options.data.templates}
          noAccount={options.data.accounts.length === 0}
          value={templateId}
          onChange={(id) => {
            if (id !== templateId) setMapping({});
            setTemplateId(id);
          }}
          mediaLink={mediaLink}
          onMediaLink={setMediaLink}
          excludeUs={options.data.exclude_us_marketing}
        />
      ) : step === 2 && template ? (
        <PersonalizationStep template={template} mapping={mapping} onChange={setMapping} sources={options.data.sources} mediaLink={mediaLink} />
      ) : step === 3 ? (
        <ReviewStep campaign={campaign} onEdit={(s) => setStep(s)} onLaunched={() => qc.invalidateQueries({ queryKey: ["campaign", campaign.id] })} />
      ) : null}

      {step < 3 ? (
        <div className="flex justify-between gap-2">
          <Button variant="secondary" onClick={() => go(step - 1)} disabled={step === 0 || saving}>
            Back
          </Button>
          <div className="flex gap-2">
            <Button variant="ghost" onClick={() => persist().then((ok) => ok && toast.success("Draft saved."))} disabled={saving}>
              Save draft
            </Button>
            <Button onClick={() => go(step + 1)} disabled={!canContinue || saving}>
              {saving ? "Saving…" : step === 2 ? "Check and review" : "Continue"}
            </Button>
          </div>
        </div>
      ) : null}

      <ConfirmDialog
        open={removing}
        onOpenChange={setRemoving}
        title={`Delete "${campaign.name}"?`}
        body="This draft was never sent. Deleting it removes its setup; contacts and segments are not affected."
        confirmLabel="Delete draft"
        onConfirm={async () => {
          try {
            await campaignsService.remove(campaign.id);
            qc.invalidateQueries({ queryKey: ["campaigns"] });
            router.push("/campaigns");
          } catch (e) {
            toast.error(errorMessage(e));
          }
        }}
      />
    </div>
  );
}

// ---------------------------------------------------------------- step 1

function AudienceStep({ campaignId, audience, onChange, options }: { campaignId: number; audience: Audience; onChange: (a: Audience) => void; options: CampaignOptions }) {
  const meta = useQuery({ queryKey: ["segment-fields"], queryFn: segmentsService.fields });
  const [showRules, setShowRules] = useState(countRules(audience.rules) > 0);
  const body = useMemo(
    () => JSON.stringify({ ...audience, rules: audience.rules && countRules(cleanGroup(audience.rules)) ? cleanGroup(audience.rules) : null }),
    [audience],
  );
  const debounced = useDebounced(body, 450);
  const parsed = JSON.parse(debounced) as Audience;
  const hasSelection = !!parsed.segment_id || parsed.group_ids.length > 0 || !!parsed.rules;
  const preview = useQuery({
    queryKey: ["audience-preview", campaignId, debounced],
    queryFn: () => campaignsService.audiencePreview(campaignId, parsed),
    enabled: hasSelection,
    placeholderData: keepPreviousData,
    retry: false,
  });
  const previewErrors = preview.error instanceof ApiError ? Object.values(preview.error.errors).flat() : [];

  return (
    <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_340px]">
      <Panel>
        <PanelHeader title="Who should receive it?" description="Combine a saved segment, groups and extra filters. Contacts must match all the parts you choose." />
        <div className="space-y-5 p-4">
          <Field id="a-seg" label="Saved segment" hint={options.segments.length ? undefined : "No segments yet. Create them on the Segments page."}>
            <Select id="a-seg" value={audience.segment_id ?? ""} onChange={(e) => onChange({ ...audience, segment_id: e.target.value ? Number(e.target.value) : null })}>
              <option value="">No segment</option>
              {options.segments.map((s) => (
                <option key={s.id} value={s.id}>
                  {s.name}
                  {s.last_count !== null ? ` (${formatNumber(s.last_count)})` : ""}
                </option>
              ))}
            </Select>
          </Field>
          <div className="space-y-1.5">
            <p className="text-[13px] font-medium text-ink">Groups</p>
            <ChipPicker
              options={options.groups.map((g) => ({ value: g.id, label: `${g.name} (${formatNumber(g.member_count)})` }))}
              value={audience.group_ids}
              onChange={(ids) => onChange({ ...audience, group_ids: ids })}
              empty="No groups yet"
              label="Add a group"
            />
            <p className="text-2xs text-muted">Several groups mean: in any of them.</p>
          </div>
          <div className="space-y-2">
            {showRules ? (
              meta.data ? (
                <>
                  <p className="text-[13px] font-medium text-ink">Extra filters</p>
                  <RuleBuilder value={audience.rules ?? emptyGroup()} onChange={(g: RuleGroup) => onChange({ ...audience, rules: g })} meta={meta.data} />
                  <Button
                    variant="ghost"
                    size="sm"
                    onClick={() => {
                      setShowRules(false);
                      onChange({ ...audience, rules: null });
                    }}
                  >
                    Remove extra filters
                  </Button>
                </>
              ) : (
                <Skeleton className="h-20" />
              )
            ) : (
              <Button
                variant="secondary"
                size="sm"
                onClick={() => {
                  setShowRules(true);
                  onChange({ ...audience, rules: { match: "all", rules: [{ field: "", op: "" }] } });
                }}
              >
                <i className="bi bi-funnel" aria-hidden /> Add filters
              </Button>
            )}
          </div>
        </div>
      </Panel>
      <Panel className="self-start lg:sticky lg:top-4">
        <PanelHeader title="Audience" description={preview.isFetching ? "Counting…" : "Live count, with the same checks as launch"} />
        <div className="space-y-4 p-4">
          {!hasSelection ? (
            <p className="text-[13px] text-muted">Choose a segment, a group or a filter to see who will receive the campaign.</p>
          ) : previewErrors.length ? (
            <ul className="space-y-1 text-[13px] text-danger">
              {previewErrors.map((m) => (
                <li key={m}>{m}</li>
              ))}
            </ul>
          ) : (
            <>
              <AudienceBreakdown data={preview.data} loading={preview.isFetching} />
              {preview.data ? <SampleTable rows={preview.data.sample} labels={preview.data.reason_labels} /> : null}
            </>
          )}
        </div>
      </Panel>
    </div>
  );
}

// ---------------------------------------------------------------- step 2

function TemplateStep({
  templates,
  noAccount,
  value,
  onChange,
  mediaLink,
  onMediaLink,
  excludeUs,
}: {
  templates: CampaignTemplate[];
  noAccount: boolean;
  value: number | null;
  onChange: (id: number) => void;
  mediaLink: string;
  onMediaLink: (v: string) => void;
  excludeUs: boolean;
}) {
  const selected = templates.find((t) => t.id === value) ?? null;
  const mediaKind = selected?.requirements.header && ["IMAGE", "VIDEO", "DOCUMENT"].includes(selected.requirements.header) ? selected.requirements.header.toLowerCase() : null;
  const linkBad = mediaLink !== "" && !/^https:\/\/\S+$/.test(mediaLink.trim());

  if (noAccount || templates.length === 0) {
    return (
      <Panel className="p-5 text-sm">
        <p className="font-semibold">{noAccount ? "No WhatsApp number is connected." : "No approved templates yet."}</p>
        <p className="mt-1 text-muted">
          {noAccount ? "Connect a number on the WhatsApp connection page first." : "Create templates in WhatsApp Manager. Once Meta approves them, sync them on the Templates page."}
        </p>
      </Panel>
    );
  }

  return (
    <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_380px]">
      <Panel>
        <PanelHeader title="Choose an approved template" description="Only templates Meta has approved can be sent. The language is part of the template." />
        <ul role="radiogroup" aria-label="Templates" className="divide-y divide-line">
          {templates.map((t) => {
            const body = t.components.find((c) => c.type === "BODY")?.text ?? "";
            return (
              <li key={t.id}>
                <button
                  type="button"
                  role="radio"
                  aria-checked={t.id === value}
                  onClick={() => onChange(t.id)}
                  className={cn("flex w-full gap-3 px-4 py-3 text-left hover:bg-canvas/70", t.id === value && "bg-accent-soft/40")}
                >
                  <span className={cn("mt-0.5 grid size-4 shrink-0 place-items-center rounded-full border", t.id === value ? "border-accent" : "border-line-strong")}>
                    {t.id === value ? <span className="size-2 rounded-full bg-accent" /> : null}
                  </span>
                  <span className="min-w-0 flex-1">
                    <span className="flex flex-wrap items-center gap-2">
                      <span className="font-medium text-ink">{t.name}</span>
                      <span className="text-[13px] text-muted">{t.language}</span>
                      <Badge tone={t.category === "MARKETING" ? "info" : "neutral"}>{t.category.toLowerCase()}</Badge>
                      {t.slots.length ? <span className="text-2xs text-muted">{t.slots.length} to fill</span> : null}
                    </span>
                    <span className="mt-0.5 line-clamp-2 block text-[13px] text-ink-soft">{body}</span>
                  </span>
                </button>
              </li>
            );
          })}
        </ul>
      </Panel>
      <div className="space-y-4">
        {selected ? (
          <>
            <TemplatePreview components={selected.components} values={{ mediaLink: mediaLink && !linkBad ? mediaLink : undefined }} />
            {mediaKind ? (
              <Panel className="p-4">
                <Field
                  id="t-media"
                  label={`Header ${mediaKind} link`}
                  error={linkBad ? "Use a public https link." : undefined}
                  hint={`Every recipient gets the same ${mediaKind}. Use a public https link to the file.`}
                >
                  <Input id="t-media" value={mediaLink} onChange={(e) => onMediaLink(e.target.value)} placeholder="https://" aria-invalid={linkBad} />
                </Field>
              </Panel>
            ) : null}
            {selected.category === "MARKETING" && excludeUs ? (
              <p className="rounded-[var(--radius-control)] bg-info-soft p-3 text-[13px] text-info">
                Marketing templates are not delivered to US (+1) numbers at present, so those contacts will be left out.
              </p>
            ) : null}
          </>
        ) : (
          <Panel className="p-4 text-[13px] text-muted">Select a template to preview it.</Panel>
        )}
      </div>
    </div>
  );
}

// ---------------------------------------------------------------- step 3

function PersonalizationStep({
  template,
  mapping,
  onChange,
  sources,
  mediaLink,
}: {
  template: CampaignTemplate;
  mapping: Mapping;
  onChange: (m: Mapping) => void;
  sources: CampaignOptions["sources"];
  mediaLink: string;
}) {
  const set = (part: "header" | "body" | "buttons", key: string, entry: MappingEntry) => onChange({ ...mapping, [part]: { ...(mapping[part] ?? {}), [key]: entry } });

  // Sensible defaults the first time: first variable = first name with a fallback.
  useEffect(() => {
    if (Object.keys(mapping).length || !template.slots.length) return;
    const first = template.slots.find((s) => s.part === "body");
    if (first) onChange({ body: { [first.key]: { source: "field", field: "first_name", fallback: "there" } } });
  }, [template.id]); // eslint-disable-line react-hooks/exhaustive-deps

  const labelOf = (e?: MappingEntry) => {
    if (!e) return "";
    if (e.source === "static") return e.value ?? "";
    return `[${sources.find((s) => s.key === e.field)?.label ?? e.field}]`;
  };
  const named = template.requirements.format === "NAMED";
  const previewValues = (part: "header" | "body") => {
    const vars = part === "body" ? template.requirements.body_variables : template.requirements.header_variables;
    if (named) return Object.fromEntries(vars.map((v) => [v, labelOf(mapping[part]?.[v])]));
    return vars.map((v) => labelOf(mapping[part]?.[v]));
  };

  if (!template.slots.length) {
    return (
      <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_380px]">
        <Panel className="p-5 text-sm">
          <p className="font-semibold">Nothing to personalize</p>
          <p className="mt-1 text-muted">This template has no variables, so every recipient gets the same message.</p>
        </Panel>
        <TemplatePreview components={template.components} values={{ mediaLink: mediaLink || undefined }} />
      </div>
    );
  }

  return (
    <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_380px]">
      <Panel>
        <PanelHeader
          title="Fill the template variables"
          description="Use a contact field, with a fallback for contacts who don't have it, or fixed text that's the same for everyone."
        />
        <ul className="divide-y divide-line">
          {template.slots.map((slot) => {
            const e = mapping[slot.part]?.[slot.key];
            const mode = e?.source === "static" ? "static" : e?.field ? `field:${e.field}` : "";
            return (
              <li key={`${slot.part}-${slot.key}`} className="grid gap-2 px-4 py-3 sm:grid-cols-[150px_1fr_1fr] sm:items-start">
                <p className="pt-2 text-[13px] font-medium text-ink">{slot.label}</p>
                <Select
                  aria-label={`${slot.label} source`}
                  value={mode}
                  onChange={(ev) => {
                    const v = ev.target.value;
                    if (v === "static") set(slot.part, slot.key, { source: "static", value: e?.source === "static" ? e.value : "" });
                    else set(slot.part, slot.key, { source: "field", field: v.slice(6), fallback: e?.fallback ?? "" });
                  }}
                >
                  <option value="" disabled>
                    Choose what goes here
                  </option>
                  <option value="static">Fixed text</option>
                  <optgroup label="Contact fields">
                    {sources
                      .filter((s) => !s.custom)
                      .map((s) => (
                        <option key={s.key} value={`field:${s.key}`}>
                          {s.label}
                        </option>
                      ))}
                  </optgroup>
                  {sources.some((s) => s.custom) ? (
                    <optgroup label="Custom fields">
                      {sources
                        .filter((s) => s.custom)
                        .map((s) => (
                          <option key={s.key} value={`field:${s.key}`}>
                            {s.label}
                          </option>
                        ))}
                    </optgroup>
                  ) : null}
                </Select>
                {e?.source === "static" ? (
                  <Input
                    aria-label={`${slot.label} text`}
                    value={e.value ?? ""}
                    onChange={(ev) => set(slot.part, slot.key, { source: "static", value: ev.target.value })}
                    placeholder={slot.part === "buttons" ? "End of the link, e.g. spring" : "Text for everyone"}
                    maxLength={slot.part === "buttons" && slot.label.includes("code") ? 15 : 1024}
                  />
                ) : e?.source === "field" ? (
                  <Input
                    aria-label={`${slot.label} fallback`}
                    value={e.fallback ?? ""}
                    onChange={(ev) => set(slot.part, slot.key, { ...e, fallback: ev.target.value })}
                    placeholder="Fallback if empty (optional)"
                  />
                ) : (
                  <span />
                )}
              </li>
            );
          })}
        </ul>
        <p className="border-t border-line px-4 py-3 text-2xs text-muted">
          A contact with an empty field and no fallback is left out of the campaign rather than sent a broken message. Line breaks in contact data are turned into spaces.
        </p>
      </Panel>
      <div className="space-y-2">
        <TemplatePreview components={template.components} values={{ header: previewValues("header"), body: previewValues("body"), mediaLink: mediaLink || undefined }} />
        <p className="text-2xs text-muted">Fields show in brackets. The next step previews real messages for sample contacts.</p>
      </div>
    </div>
  );
}

