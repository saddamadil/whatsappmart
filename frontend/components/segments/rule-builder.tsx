"use client";

import { Button } from "@/components/ui/button";
import { Select } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { cn } from "@/lib/utils";
import { isGroup, type Rule, type RuleGroup, type SegmentField, type SegmentFieldsResponse } from "@/types/campaigns";

const OP_LABELS: Record<string, string> = {
  is: "is",
  is_not: "is not",
  in: "is any of",
  not_in: "is none of",
  has_all: "has all of",
  contains: "contains",
  not_contains: "does not contain",
  starts_with: "starts with",
  is_empty: "is empty",
  is_not_empty: "is not empty",
  within_days: "in the last",
  not_within_days: "not in the last",
  before: "is before",
  after: "is after",
  eq: "=",
  neq: "≠",
  gt: ">",
  gte: "≥",
  lt: "<",
  lte: "≤",
  is_true: "is yes",
  is_false: "is not yes",
};

const NO_VALUE = ["is_empty", "is_not_empty", "is_true", "is_false"];
const MULTI = ["in", "not_in", "has_all"];
const MAX_DEPTH = 3;

const ENUM_LABELS: Record<string, string> = {
  active: "Active",
  invalid: "Invalid",
  opted_in: "Opted in",
  unknown: "Unknown",
  opted_out: "Opted out",
};

export function emptyGroup(): RuleGroup {
  return { match: "all", rules: [] };
}

/** Removes rules with no field (half-built rows) before saving or previewing. */
export function cleanGroup(g: RuleGroup): RuleGroup {
  return {
    match: g.match,
    rules: g.rules
      .map((r) => (isGroup(r) ? cleanGroup(r) : r))
      .filter((r) => (isGroup(r) ? r.rules.length > 0 : !!r.field && !!r.op)),
  };
}

export function countRules(g: RuleGroup | null | undefined): number {
  if (!g) return 0;
  return g.rules.reduce((n, r) => n + (isGroup(r) ? countRules(r) : 1), 0);
}

/** AND/OR rule tree editor. Rules only narrow the audience; eligibility is applied by the server. */
export function RuleBuilder({
  value,
  onChange,
  meta,
  depth = 1,
  onRemove,
}: {
  value: RuleGroup;
  onChange: (g: RuleGroup) => void;
  meta: SegmentFieldsResponse;
  depth?: number;
  onRemove?: () => void;
}) {
  const set = (i: number, r: Rule | RuleGroup) => onChange({ ...value, rules: value.rules.map((x, j) => (j === i ? r : x)) });
  const remove = (i: number) => onChange({ ...value, rules: value.rules.filter((_, j) => j !== i) });
  const add = (r: Rule | RuleGroup) => onChange({ ...value, rules: [...value.rules, r] });
  const joiner = value.match === "all" ? "and" : "or";

  return (
    <div className={cn("space-y-2", depth > 1 && "rounded-[var(--radius-control)] border border-dashed border-line-strong bg-canvas/60 p-3")}>
      <div className="flex flex-wrap items-center gap-2 text-[13px] text-ink-soft">
        <span>Match</span>
        <Select
          aria-label="Match all or any rules"
          value={value.match}
          onChange={(e) => onChange({ ...value, match: e.target.value as "all" | "any" })}
          className="h-8 w-auto py-0 text-[13px]"
        >
          <option value="all">all of these rules</option>
          <option value="any">any of these rules</option>
        </Select>
        {onRemove ? (
          <Button variant="ghost" size="sm" className="ml-auto" onClick={onRemove}>
            Remove group
          </Button>
        ) : null}
      </div>

      {value.rules.length === 0 ? <p className="text-[13px] text-muted">No rules yet. Add one below.</p> : null}

      <ol className="space-y-2">
        {value.rules.map((r, i) => (
          <li key={i} className="space-y-2">
            {i > 0 ? <p className="text-2xs font-semibold text-muted">{joiner}</p> : null}
            {isGroup(r) ? (
              <RuleBuilder value={r} onChange={(g) => set(i, g)} meta={meta} depth={depth + 1} onRemove={() => remove(i)} />
            ) : (
              <RuleRow rule={r} meta={meta} onChange={(nr) => set(i, nr)} onRemove={() => remove(i)} />
            )}
          </li>
        ))}
      </ol>

      <div className="flex flex-wrap gap-2 pt-1">
        <Button variant="secondary" size="sm" onClick={() => add({ field: "", op: "" })}>
          <i className="bi bi-plus-lg" aria-hidden /> Add rule
        </Button>
        {depth < MAX_DEPTH ? (
          <Button variant="ghost" size="sm" onClick={() => add({ match: value.match === "all" ? "any" : "all", rules: [{ field: "", op: "" }] })}>
            <i className="bi bi-diagram-2" aria-hidden /> Add group
          </Button>
        ) : null}
      </div>
    </div>
  );
}

function RuleRow({ rule, meta, onChange, onRemove }: { rule: Rule; meta: SegmentFieldsResponse; onChange: (r: Rule) => void; onRemove: () => void }) {
  const field = meta.fields.find((f) => f.key === rule.field);
  const standard = meta.fields.filter((f) => !f.custom);
  const custom = meta.fields.filter((f) => f.custom);

  const pickField = (key: string) => {
    const f = meta.fields.find((x) => x.key === key);
    onChange({ field: key, op: f?.ops[0] ?? "", value: f && MULTI.includes(f.ops[0]) ? [] : "" });
  };
  const pickOp = (op: string) => {
    const wasMulti = MULTI.includes(rule.op);
    const isMulti = MULTI.includes(op);
    onChange({ ...rule, op, value: NO_VALUE.includes(op) ? null : wasMulti === isMulti ? rule.value : isMulti ? [] : "" });
  };

  return (
    <div className="flex flex-wrap items-start gap-2">
      <Select aria-label="Field" value={rule.field} onChange={(e) => pickField(e.target.value)} className="h-9 w-44">
        <option value="" disabled>
          Choose a field
        </option>
        {standard.map((f) => (
          <option key={f.key} value={f.key}>
            {f.label}
          </option>
        ))}
        {custom.length ? (
          <optgroup label="Custom fields">
            {custom.map((f) => (
              <option key={f.key} value={f.key}>
                {f.label}
              </option>
            ))}
          </optgroup>
        ) : null}
      </Select>
      {field ? (
        <Select aria-label="Condition" value={rule.op} onChange={(e) => pickOp(e.target.value)} className="h-9 w-40">
          {field.ops.map((op) => (
            <option key={op} value={op}>
              {OP_LABELS[op] ?? op}
            </option>
          ))}
        </Select>
      ) : null}
      {field && !NO_VALUE.includes(rule.op) ? (
        <div className="min-w-48 flex-1">
          <ValueInput field={field} rule={rule} meta={meta} onChange={(v) => onChange({ ...rule, value: v })} />
        </div>
      ) : null}
      <Button variant="ghost" size="icon" aria-label="Remove rule" onClick={onRemove} className="ml-auto">
        <i className="bi bi-x-lg" aria-hidden />
      </Button>
    </div>
  );
}

function ValueInput({ field, rule, meta, onChange }: { field: SegmentField; rule: Rule; meta: SegmentFieldsResponse; onChange: (v: Rule["value"]) => void }) {
  const op = rule.op;

  if (field.type === "group" || field.type === "tag") {
    const items = field.type === "group" ? meta.groups : meta.tags;
    return (
      <ChipPicker
        options={items.map((g) => ({ value: g.id, label: g.name }))}
        value={(rule.value as number[]) ?? []}
        onChange={onChange}
        empty={field.type === "group" ? "No groups yet" : "No tags yet"}
      />
    );
  }
  if (field.type === "enum" || (field.type === "select" && !MULTI.includes(op))) {
    return (
      <Select aria-label={field.label} value={String(rule.value ?? "")} onChange={(e) => onChange(e.target.value)} className="h-9">
        <option value="" disabled>
          Choose
        </option>
        {(field.options ?? []).map((o) => (
          <option key={o} value={o}>
            {ENUM_LABELS[o] ?? o}
          </option>
        ))}
      </Select>
    );
  }
  if (field.type === "select") {
    return <ChipPicker options={(field.options ?? []).map((o) => ({ value: o, label: o }))} value={(rule.value as string[]) ?? []} onChange={onChange} empty="No options" />;
  }
  if (field.type === "date") {
    if (op === "within_days" || op === "not_within_days") {
      return (
        <div className="flex items-center gap-2">
          <Input type="number" min={1} max={3650} aria-label="Days" value={String(rule.value ?? "")} onChange={(e) => onChange(e.target.value === "" ? "" : Number(e.target.value))} className="h-9 w-24" />
          <span className="text-[13px] text-muted">days</span>
        </div>
      );
    }
    return <Input type="date" aria-label={field.label} value={String(rule.value ?? "")} onChange={(e) => onChange(e.target.value)} className="h-9" />;
  }
  if (field.type === "number") {
    return <Input type="number" aria-label={field.label} value={String(rule.value ?? "")} onChange={(e) => onChange(e.target.value === "" ? "" : Number(e.target.value))} className="h-9" />;
  }

  // Text: suggestions from existing contact values
  const listId = `sugg-${field.key}`;
  const suggestions = meta.suggestions[field.key] ?? [];
  if (MULTI.includes(op)) {
    const arr = Array.isArray(rule.value) ? (rule.value as string[]) : [];
    return (
      <div>
        <Input
          aria-label={field.label}
          list={suggestions.length ? listId : undefined}
          defaultValue={arr.join(", ")}
          placeholder={field.key === "country" ? "US, CA, GB" : "Separate values with commas"}
          onBlur={(e) => onChange(e.target.value.split(",").map((s) => s.trim()).filter(Boolean))}
          className="h-9"
        />
        <Datalist id={listId} items={suggestions} />
      </div>
    );
  }
  return (
    <div>
      <Input
        aria-label={field.label}
        list={suggestions.length ? listId : undefined}
        value={String(rule.value ?? "")}
        placeholder={field.key === "country" ? "Two-letter code, e.g. US" : undefined}
        onChange={(e) => onChange(e.target.value)}
        className="h-9"
      />
      <Datalist id={listId} items={suggestions} />
    </div>
  );
}

function Datalist({ id, items }: { id: string; items: string[] }) {
  if (!items.length) return null;
  return (
    <datalist id={id}>
      {items.map((s) => (
        <option key={s} value={s} />
      ))}
    </datalist>
  );
}

/** Multi-select as removable chips plus an "add" dropdown. */
export function ChipPicker<T extends string | number>({
  options,
  value,
  onChange,
  empty,
  label = "Add",
}: {
  options: { value: T; label: string }[];
  value: T[];
  onChange: (v: T[]) => void;
  empty: string;
  label?: string;
}) {
  const remaining = options.filter((o) => !value.includes(o.value));
  return (
    <div className="flex min-h-9 flex-wrap items-center gap-1.5">
      {value.map((v) => {
        const o = options.find((x) => x.value === v);
        return (
          <span key={String(v)} className="inline-flex items-center gap-1 rounded-full bg-info-soft py-0.5 pl-2.5 pr-1 text-[13px] text-info">
            {o?.label ?? `#${v}`}
            <button type="button" aria-label={`Remove ${o?.label ?? v}`} className="grid size-5 place-items-center rounded-full hover:bg-info/15" onClick={() => onChange(value.filter((x) => x !== v))}>
              <i className="bi bi-x" aria-hidden />
            </button>
          </span>
        );
      })}
      {options.length === 0 ? (
        <span className="text-[13px] text-muted">{empty}</span>
      ) : remaining.length ? (
        <Select
          aria-label={label}
          value=""
          onChange={(e) => {
            const picked = options.find((o) => String(o.value) === e.target.value);
            if (picked) onChange([...value, picked.value]);
          }}
          className="h-8 w-auto py-0 text-[13px]"
        >
          <option value="">{value.length ? "Add another" : "Choose"}</option>
          {remaining.map((o) => (
            <option key={String(o.value)} value={String(o.value)}>
              {o.label}
            </option>
          ))}
        </Select>
      ) : null}
    </div>
  );
}
