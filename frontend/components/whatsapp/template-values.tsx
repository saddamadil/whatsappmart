"use client";

import { Field } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import type { TemplateRequirements } from "@/types/whatsapp";

export interface TemplateValues {
  header: Record<string, string>;
  body: Record<string, string>;
  buttons: Record<number, string>;
  mediaLink: string;
}

export const emptyValues = (): TemplateValues => ({ header: {}, body: {}, buttons: {}, mediaLink: "" });

/** Converts form values to the API shape: positional values as ordered arrays, named as objects. */
export function toApiValues(req: TemplateRequirements, v: TemplateValues) {
  const pack = (vars: string[], bag: Record<string, string>) => (req.format === "NAMED" ? Object.fromEntries(vars.map((k) => [k, bag[k] ?? ""])) : vars.map((k) => bag[k] ?? ""));
  return {
    header: pack(req.header_variables, v.header),
    body: pack(req.body_variables, v.body),
    buttons: v.buttons,
    ...(req.header && req.header !== "TEXT" ? { header_media: { link: v.mediaLink } } : {}),
  };
}

export function TemplateValuesForm({ req, values, onChange }: { req: TemplateRequirements; values: TemplateValues; onChange: (v: TemplateValues) => void }) {
  const needsMedia = req.header === "IMAGE" || req.header === "VIDEO" || req.header === "DOCUMENT";
  const nothing = !needsMedia && !req.header_variables.length && !req.body_variables.length && !req.buttons.length;
  if (nothing) return <p className="text-[13px] text-muted">This template has no variables.</p>;

  const label = (v: string) => (req.format === "NAMED" ? `{{${v}}}` : `{{${v}}}`);
  return (
    <div className="space-y-3">
      {needsMedia ? (
        <Field id="tv-media" label={`Header ${req.header?.toLowerCase()} link`} hint="A public https link to the file">
          <Input id="tv-media" type="url" placeholder="https://" value={values.mediaLink} onChange={(e) => onChange({ ...values, mediaLink: e.target.value })} />
        </Field>
      ) : null}
      {req.header_variables.map((v) => (
        <Field key={`h${v}`} id={`tv-h-${v}`} label={`Header ${label(v)}`}>
          <Input id={`tv-h-${v}`} value={values.header[v] ?? ""} onChange={(e) => onChange({ ...values, header: { ...values.header, [v]: e.target.value } })} />
        </Field>
      ))}
      {req.body_variables.map((v) => (
        <Field key={`b${v}`} id={`tv-b-${v}`} label={`Body ${label(v)}`}>
          <Input id={`tv-b-${v}`} value={values.body[v] ?? ""} onChange={(e) => onChange({ ...values, body: { ...values.body, [v]: e.target.value } })} />
        </Field>
      ))}
      {req.buttons.map((b) => (
        <Field key={`btn${b.index}`} id={`tv-btn-${b.index}`} label={`Button "${b.text}" ${b.type === "url" ? "link ending" : "code"}`}>
          <Input id={`tv-btn-${b.index}`} value={values.buttons[b.index] ?? ""} onChange={(e) => onChange({ ...values, buttons: { ...values.buttons, [b.index]: e.target.value } })} />
        </Field>
      ))}
    </div>
  );
}
