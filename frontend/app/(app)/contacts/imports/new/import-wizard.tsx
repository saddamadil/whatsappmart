"use client";

import { useQuery } from "@tanstack/react-query";
import { useRouter } from "next/navigation";
import { useMemo, useRef, useState } from "react";
import { toast } from "sonner";
import { CountrySelect } from "@/components/contacts/country-select";
import { Button } from "@/components/ui/button";
import { Field, Select } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { Panel, PanelHeader } from "@/components/ui/panel";
import { Table, Td, Th } from "@/components/ui/table";
import { ApiError } from "@/lib/api";
import { errorMessage } from "@/lib/errors";
import { cn } from "@/lib/utils";
import { customFieldsService, groupsService, importsService, tagsService } from "@/services/contacts";
import type { ContactImport, DuplicatePolicy } from "@/types/contacts";

const TARGETS: [string, string][] = [
  ["ignore", "Don't import"],
  ["phone_e164", "WhatsApp number (required)"],
  ["name", "Name"],
  ["email", "Email"],
  ["company", "Company"],
  ["industry", "Industry"],
  ["product_interest", "Product interest"],
  ["city", "City"],
  ["state", "State or region"],
  ["country", "Country (2-letter code)"],
  ["source", "Source"],
  ["tags", "Tags (comma separated)"],
];

const POLICIES: { value: DuplicatePolicy; title: string; body: string }[] = [
  { value: "skip", title: "Leave them as they are", body: "Existing contacts are not changed. Recommended." },
  { value: "update_empty", title: "Fill in missing details", body: "Only empty fields are filled from the file." },
  { value: "update_all", title: "Overwrite with the file", body: "Non-empty values in the file replace what is stored." },
];

const STEPS = ["Upload file", "Match columns", "Import"];

export function ImportWizard() {
  const router = useRouter();
  const [imp, setImp] = useState<ContactImport | null>(null);
  const [uploading, setUploading] = useState(false);
  const [uploadError, setUploadError] = useState<string | null>(null);
  const [dragging, setDragging] = useState(false);
  const inputRef = useRef<HTMLInputElement>(null);

  const [mapping, setMapping] = useState<string[]>([]);
  const [country, setCountry] = useState(process.env.NEXT_PUBLIC_DEFAULT_REGION || "US");
  const [policy, setPolicy] = useState<DuplicatePolicy>("skip");
  const [groupId, setGroupId] = useState("");
  const [tagId, setTagId] = useState("");
  const [source, setSource] = useState("import");
  const [starting, setStarting] = useState(false);
  const [mapError, setMapError] = useState<string | null>(null);

  const fields = useQuery({ queryKey: ["custom-fields"], queryFn: customFieldsService.list });
  const groups = useQuery({ queryKey: ["groups"], queryFn: groupsService.list });
  const tags = useQuery({ queryKey: ["tags"], queryFn: tagsService.list });

  const targets = useMemo<[string, string][]>(
    () => [...TARGETS, ...(fields.data ?? []).map((f) => [`custom:${f.field_key}`, `Custom: ${f.field_label}`] as [string, string])],
    [fields.data],
  );

  const upload = async (file: File) => {
    setUploadError(null);
    if (!/\.(csv|txt|xlsx)$/i.test(file.name)) {
      setUploadError("Choose a .csv or .xlsx file.");
      return;
    }
    if (file.size > 50 * 1024 * 1024) {
      setUploadError("The file is larger than 50 MB. Split it into smaller files.");
      return;
    }
    setUploading(true);
    try {
      const r = await importsService.upload(file);
      setImp(r);
      setMapping(r.preview?.suggested_mapping ?? []);
    } catch (e) {
      setUploadError(errorMessage(e));
    } finally {
      setUploading(false);
    }
  };

  const phoneColumns = mapping.filter((m) => m === "phone_e164").length;
  const duplicateTargets = mapping.filter((m, i) => m !== "ignore" && mapping.indexOf(m) !== i);

  const start = async () => {
    if (!imp) return;
    setMapError(null);
    setStarting(true);
    try {
      await importsService.start(imp.id, {
        mapping,
        default_country: country,
        duplicate_policy: policy,
        group_id: groupId ? Number(groupId) : null,
        tag_ids: tagId ? [Number(tagId)] : [],
        source: source || "import",
      });
      toast.success("Import started. You can leave this page; it keeps running.");
      router.push(`/contacts/imports/${imp.id}`);
    } catch (e) {
      setMapError(e instanceof ApiError ? e.message : errorMessage(e));
    } finally {
      setStarting(false);
    }
  };

  const step = imp ? 1 : 0;

  return (
    <div className="space-y-4">
      <ol className="flex flex-wrap items-center gap-2 text-[13px]" aria-label="Import steps">
        {STEPS.map((s, i) => (
          <li key={s} className="flex items-center gap-2">
            <span
              className={cn(
                "grid h-6 w-6 place-items-center rounded-full text-2xs font-semibold",
                i < step ? "bg-accent text-white" : i === step ? "bg-ink text-white" : "border border-line-strong text-muted",
              )}
              aria-current={i === step ? "step" : undefined}
            >
              {i < step ? <i className="bi bi-check-lg" aria-hidden /> : i + 1}
            </span>
            <span className={i === step ? "font-medium text-ink" : "text-muted"}>{s}</span>
            {i < STEPS.length - 1 ? <span className="mx-1 h-px w-6 bg-line-strong" aria-hidden /> : null}
          </li>
        ))}
      </ol>

      {!imp ? (
        <Panel>
          <PanelHeader title="Upload a spreadsheet" description="CSV or Excel (.xlsx), up to 50 MB and 100,000+ rows. The first row must be the column names." />
          <div className="p-4">
            <div
              onDragOver={(e) => {
                e.preventDefault();
                setDragging(true);
              }}
              onDragLeave={() => setDragging(false)}
              onDrop={(e) => {
                e.preventDefault();
                setDragging(false);
                const f = e.dataTransfer.files[0];
                if (f) upload(f);
              }}
              className={cn(
                "flex flex-col items-center justify-center gap-2 rounded-[var(--radius-panel)] border-2 border-dashed px-6 py-12 text-center",
                dragging ? "border-accent bg-accent-soft/50" : "border-line-strong",
              )}
            >
              <i className="bi bi-file-earmark-spreadsheet text-3xl text-muted" aria-hidden />
              <p className="text-sm text-ink">{uploading ? "Reading the file…" : "Drop the file here"}</p>
              <Button variant="secondary" disabled={uploading} onClick={() => inputRef.current?.click()}>
                Choose file
              </Button>
              <input
                ref={inputRef}
                type="file"
                accept=".csv,.xlsx,.txt,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                className="sr-only"
                onChange={(e) => e.target.files?.[0] && upload(e.target.files[0])}
              />
              {uploadError ? (
                <p role="alert" className="text-[13px] text-danger">
                  {uploadError}
                </p>
              ) : null}
            </div>
            <ul className="mt-4 space-y-1 text-[13px] text-muted">
              <li>Numbers can be in any format. Numbers without a country code are read using the country you choose in the next step.</li>
              <li>Format the phone column as text in Excel, so long numbers don&apos;t turn into 2.12E+11.</li>
              <li>Imported contacts never get consent automatically, and existing opt-outs are never changed.</li>
            </ul>
          </div>
        </Panel>
      ) : (
        <>
          <Panel>
            <PanelHeader
              title={`Match the columns in ${imp.file_name}`}
              description="We guessed from the column names. Check each one; columns set to Don't import are skipped."
              actions={
                <Button variant="ghost" size="sm" onClick={() => setImp(null)}>
                  Choose another file
                </Button>
              }
            />
            <Table>
              <thead>
                <tr>
                  <Th>Column in file</Th>
                  <Th>Example values</Th>
                  <Th className="w-72">Import as</Th>
                </tr>
              </thead>
              <tbody>
                {(imp.preview?.headers ?? []).map((h, i) => {
                  const examples = (imp.preview?.sample ?? []).map((r) => r[i]).filter(Boolean).slice(0, 3);
                  const dup = mapping[i] !== "ignore" && duplicateTargets.includes(mapping[i]);
                  return (
                    <tr key={i}>
                      <Td className="font-medium text-ink">{h || <span className="text-muted">Column {i + 1}</span>}</Td>
                      <Td className="max-w-80">
                        <span className="line-clamp-2 text-[13px] text-muted">{examples.join(", ") || "Empty in the first rows"}</span>
                      </Td>
                      <Td>
                        <Select
                          aria-label={`Import column ${h} as`}
                          value={mapping[i] ?? "ignore"}
                          aria-invalid={dup}
                          onChange={(e) => setMapping((m) => m.map((v, j) => (j === i ? e.target.value : v)))}
                        >
                          {targets.map(([v, l]) => (
                            <option key={v} value={v}>
                              {l}
                            </option>
                          ))}
                        </Select>
                      </Td>
                    </tr>
                  );
                })}
              </tbody>
            </Table>
          </Panel>

          <Panel>
            <PanelHeader title="Options" />
            <div className="grid gap-4 p-4 lg:grid-cols-2">
              <div className="space-y-3">
                <Field id="i-country" label="Country for numbers without a country code">
                  <CountrySelect id="i-country" value={country} onChange={setCountry} />
                </Field>
                <div className="grid gap-3 sm:grid-cols-2">
                  <Field id="i-group" label="Add everyone to a group" hint="Optional. Existing contacts in the file are added too.">
                    <Select id="i-group" value={groupId} onChange={(e) => setGroupId(e.target.value)}>
                      <option value="">No group</option>
                      {(groups.data ?? []).map((g) => (
                        <option key={g.id} value={g.id}>
                          {g.name}
                        </option>
                      ))}
                    </Select>
                  </Field>
                  <Field id="i-tag" label="Tag everyone" hint="Optional">
                    <Select id="i-tag" value={tagId} onChange={(e) => setTagId(e.target.value)}>
                      <option value="">No tag</option>
                      {(tags.data ?? []).map((t) => (
                        <option key={t.id} value={t.id}>
                          {t.name}
                        </option>
                      ))}
                    </Select>
                  </Field>
                </div>
                <Field id="i-source" label="Source label for new contacts" hint="Used when the file has no Source column">
                  <Input id="i-source" value={source} maxLength={60} onChange={(e) => setSource(e.target.value)} />
                </Field>
              </div>
              <fieldset>
                <legend className="mb-1.5 text-[13px] font-medium text-ink-soft">When a number is already in your contacts</legend>
                <div className="space-y-2">
                  {POLICIES.map((p) => (
                    <label key={p.value} className={cn("flex cursor-pointer gap-3 rounded-md border px-3 py-2.5", policy === p.value ? "border-ink bg-canvas" : "border-line-strong")}>
                      <input type="radio" name="policy" className="mt-1 accent-[var(--accent)]" checked={policy === p.value} onChange={() => setPolicy(p.value)} />
                      <span>
                        <span className="block text-sm font-medium text-ink">{p.title}</span>
                        <span className="block text-[13px] text-muted">{p.body}</span>
                      </span>
                    </label>
                  ))}
                </div>
                <p className="mt-2 text-2xs text-muted">Phone number, status and consent of existing contacts are never changed by an import.</p>
              </fieldset>
            </div>
            <div className="flex flex-wrap items-center justify-end gap-3 border-t border-line px-4 py-3">
              {phoneColumns !== 1 ? (
                <p className="mr-auto text-[13px] text-danger">Choose exactly one column as the WhatsApp number.</p>
              ) : duplicateTargets.length ? (
                <p className="mr-auto text-[13px] text-danger">Each field can be used once. Fix the highlighted columns.</p>
              ) : mapError ? (
                <p role="alert" className="mr-auto text-[13px] text-danger">
                  {mapError}
                </p>
              ) : null}
              <Button onClick={start} disabled={starting || phoneColumns !== 1 || duplicateTargets.length > 0}>
                {starting ? "Starting…" : "Start import"}
              </Button>
            </div>
          </Panel>
        </>
      )}
    </div>
  );
}
