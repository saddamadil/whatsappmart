"use client";

import { keepPreviousData, useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import Link from "next/link";
import { usePathname, useRouter, useSearchParams } from "next/navigation";
import { useEffect, useMemo, useState } from "react";
import { toast } from "sonner";
import { ConsentBadge, StatusBadge, TagChip } from "@/components/contacts/badges";
import { ContactFormDialog } from "@/components/contacts/contact-form-dialog";
import { ExportDialog } from "@/components/contacts/export-dialog";
import { Button } from "@/components/ui/button";
import { ConfirmDialog } from "@/components/ui/confirm";
import { Select } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { Pagination } from "@/components/ui/pagination";
import { Panel } from "@/components/ui/panel";
import { Skeleton } from "@/components/ui/skeleton";
import { EmptyRow, Table, Td, Th } from "@/components/ui/table";
import { countryName } from "@/lib/countries";
import { errorMessage } from "@/lib/errors";
import { useDebounced } from "@/lib/use-debounced";
import { cn, formatDateTime, formatNumber } from "@/lib/utils";
import { contactsService, groupsService, tagsService } from "@/services/contacts";
import type { ContactFilters } from "@/types/contacts";

const FILTER_KEYS: (keyof ContactFilters)[] = ["q", "status", "consent", "country", "source", "group_id", "tag_id", "suppressed", "import_id"];
const PER_PAGE = 25;

export function ContactsView() {
  const router = useRouter();
  const pathname = usePathname();
  const params = useSearchParams();
  const qc = useQueryClient();

  // Filters live in the URL, so a filtered list can be bookmarked or linked (e.g. from a group).
  const filters = useMemo(() => {
    const f: ContactFilters = {};
    for (const k of FILTER_KEYS) {
      const v = params.get(k);
      if (v) f[k] = v;
    }
    return f;
  }, [params]);
  const page = Number(params.get("page") ?? 1);
  const sort = params.get("sort") ?? "-created_at";

  const [search, setSearch] = useState(filters.q ?? "");
  const debounced = useDebounced(search, 350);

  const setParams = (patch: Record<string, string | undefined>, resetPage = true) => {
    const next = new URLSearchParams(params.toString());
    for (const [k, v] of Object.entries(patch)) {
      if (v) next.set(k, v);
      else next.delete(k);
    }
    if (resetPage) next.delete("page");
    router.replace(`${pathname}?${next.toString()}`, { scroll: false });
  };

  useEffect(() => {
    if ((filters.q ?? "") !== debounced) setParams({ q: debounced || undefined });
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [debounced]);

  const list = useQuery({
    queryKey: ["contacts", filters, page, sort],
    queryFn: () => contactsService.list({ ...filters, page, per_page: PER_PAGE, sort }),
    placeholderData: keepPreviousData,
  });
  const facets = useQuery({ queryKey: ["contacts", "facets"], queryFn: contactsService.facets, staleTime: 60_000 });
  const groups = useQuery({ queryKey: ["groups"], queryFn: groupsService.list });
  const tags = useQuery({ queryKey: ["tags"], queryFn: tagsService.list });

  const [selected, setSelected] = useState<Set<number>>(new Set());
  const [allMatching, setAllMatching] = useState(false);
  const [creating, setCreating] = useState(false);
  const [exporting, setExporting] = useState(false);
  const [confirmArchive, setConfirmArchive] = useState(false);
  const [filtersOpen, setFiltersOpen] = useState(false);

  // A new filter set means a new result set: drop any selection made on the old one.
  const filtersKey = JSON.stringify(filters);
  const [selectionFor, setSelectionFor] = useState(filtersKey);
  if (selectionFor !== filtersKey) {
    setSelectionFor(filtersKey);
    setSelected(new Set());
    setAllMatching(false);
  }

  const rows = list.data?.data ?? [];
  const total = list.data?.meta.total ?? 0;
  const pageIds = rows.map((r) => r.id);
  const allOnPage = pageIds.length > 0 && pageIds.every((id) => selected.has(id));
  const selectionCount = allMatching ? total : selected.size;
  const activeFilters = FILTER_KEYS.filter((k) => k !== "q" && filters[k]).length;

  const bulk = useMutation({
    mutationFn: (body: { action: string; group_id?: number; tag_ids?: number[] }) =>
      contactsService.bulk({ ...body, ...(allMatching ? { all_matching: true, filters } : { ids: [...selected] }) }),
    onSuccess: (r, vars) => {
      toast.success(`${formatNumber(r.affected)} contacts updated (${vars.action.replaceAll("_", " ")}).`);
      setSelected(new Set());
      setAllMatching(false);
      qc.invalidateQueries({ queryKey: ["contacts"] });
      qc.invalidateQueries({ queryKey: ["groups"] });
      qc.invalidateQueries({ queryKey: ["tags"] });
    },
    onError: (e) => toast.error(errorMessage(e)),
  });

  const toggle = (id: number) => {
    setAllMatching(false);
    setSelected((s) => {
      const n = new Set(s);
      if (n.has(id)) n.delete(id);
      else n.add(id);
      return n;
    });
  };

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-2">
        <div className="relative min-w-56 flex-1">
          <i className="bi bi-search pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-sm text-muted" aria-hidden />
          <Input
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search name, email, company or number"
            className="h-9 pl-9"
            aria-label="Search contacts"
          />
        </div>
        <Button variant="secondary" onClick={() => setExporting(true)}>
          <i className="bi bi-download" aria-hidden /> Export
        </Button>
        <Button variant="secondary" asChild>
          <Link href="/contacts/imports/new">
            <i className="bi bi-upload" aria-hidden /> Import
          </Link>
        </Button>
        <Button onClick={() => setCreating(true)}>
          <i className="bi bi-plus-lg" aria-hidden /> Add contact
        </Button>
        <Button variant="secondary" className="sm:hidden" onClick={() => setFiltersOpen((o) => !o)} aria-expanded={filtersOpen}>
          <i className="bi bi-funnel" aria-hidden /> Filters{activeFilters ? ` (${activeFilters})` : ""}
        </Button>
      </div>

      <div className={cn("flex-wrap items-center gap-2 sm:flex", filtersOpen ? "flex" : "hidden")}>
        <FilterSelect label="Status" value={filters.status} onChange={(v) => setParams({ status: v })} options={[["", "Active and invalid"], ["active", "Active"], ["invalid", "Invalid"], ["archived", "Archived"], ["all", "All, including archived"]]} />
        <FilterSelect label="Consent" value={filters.consent} onChange={(v) => setParams({ consent: v })} options={[["", "Any consent"], ["opted_in", "Opted in"], ["unknown", "No consent"], ["opted_out", "Opted out"]]} />
        <FilterSelect label="Suppression" value={filters.suppressed} onChange={(v) => setParams({ suppressed: v })} options={[["", "Suppressed or not"], ["0", "Not suppressed"], ["1", "Suppressed"]]} />
        <FilterSelect
          label="Country"
          value={filters.country}
          onChange={(v) => setParams({ country: v })}
          options={[["", "Any country"], ...(facets.data?.countries ?? []).map((c) => [c.value, `${countryName(c.value)} (${formatNumber(c.count)})`] as [string, string])]}
        />
        <FilterSelect
          label="Group"
          value={filters.group_id}
          onChange={(v) => setParams({ group_id: v })}
          options={[["", "Any group"], ...(groups.data ?? []).map((g) => [String(g.id), g.name] as [string, string])]}
        />
        <FilterSelect
          label="Tag"
          value={filters.tag_id}
          onChange={(v) => setParams({ tag_id: v })}
          options={[["", "Any tag"], ...(tags.data ?? []).map((t) => [String(t.id), t.name] as [string, string])]}
        />
        <FilterSelect
          label="Source"
          value={filters.source}
          onChange={(v) => setParams({ source: v })}
          options={[["", "Any source"], ...(facets.data?.sources ?? []).map((s) => [s.value, `${s.value} (${formatNumber(s.count)})`] as [string, string])]}
        />
        {activeFilters > 0 || filters.q ? (
          <Button
            variant="ghost"
            size="sm"
            onClick={() => {
              setSearch("");
              router.replace(pathname);
            }}
          >
            Clear filters
          </Button>
        ) : null}
      </div>

      {selectionCount > 0 ? (
        <BulkBar
          count={selectionCount}
          pageSelectedAll={allOnPage && !allMatching && total > pageIds.length}
          total={total}
          onSelectAllMatching={() => setAllMatching(true)}
          onClear={() => {
            setSelected(new Set());
            setAllMatching(false);
          }}
          groups={groups.data ?? []}
          tags={tags.data ?? []}
          busy={bulk.isPending}
          onAction={(a) => (a.action === "archive" ? setConfirmArchive(true) : bulk.mutate(a))}
        />
      ) : null}

      <Panel className="overflow-hidden">
        <Table>
          <thead>
            <tr>
              <Th className="w-10">
                <input
                  type="checkbox"
                  className="h-4 w-4 accent-[var(--accent)]"
                  aria-label="Select all contacts on this page"
                  checked={allOnPage}
                  onChange={() => {
                    setAllMatching(false);
                    setSelected(allOnPage ? new Set() : new Set(pageIds));
                  }}
                />
              </Th>
              <SortTh label="Contact" field="name" sort={sort} onSort={(s) => setParams({ sort: s }, false)} />
              <Th>Country</Th>
              <Th>Consent</Th>
              <Th className="hidden md:table-cell">Tags</Th>
              <Th className="hidden lg:table-cell">Source</Th>
              <SortTh label="Added" field="created_at" sort={sort} onSort={(s) => setParams({ sort: s }, false)} className="hidden sm:table-cell" />
            </tr>
          </thead>
          <tbody className={cn(list.isFetching && !list.isPending && "opacity-60 transition-opacity")}>
            {list.isPending ? (
              Array.from({ length: 8 }).map((_, i) => (
                <tr key={i}>
                  <Td colSpan={7}>
                    <Skeleton className="h-5 w-full" />
                  </Td>
                </tr>
              ))
            ) : list.isError ? (
              <EmptyRow colSpan={7}>
                {errorMessage(list.error)}{" "}
                <button className="font-medium text-accent underline" onClick={() => list.refetch()}>
                  Try again
                </button>
              </EmptyRow>
            ) : rows.length === 0 ? (
              <EmptyRow colSpan={7}>
                {activeFilters || filters.q ? (
                  "No contacts match these filters."
                ) : (
                  <>
                    No contacts yet.{" "}
                    <Link href="/contacts/imports/new" className="font-medium text-accent hover:underline">
                      Import a spreadsheet
                    </Link>{" "}
                    or add one by hand.
                  </>
                )}
              </EmptyRow>
            ) : (
              rows.map((c) => (
                <tr key={c.id} className={cn("hover:bg-canvas/70", (selected.has(c.id) || allMatching) && "bg-accent-soft/40")}>
                  <Td>
                    <input
                      type="checkbox"
                      className="h-4 w-4 accent-[var(--accent)]"
                      aria-label={`Select ${c.name ?? c.phone}`}
                      checked={allMatching || selected.has(c.id)}
                      onChange={() => toggle(c.id)}
                    />
                  </Td>
                  <Td>
                    <Link href={`/contacts/${c.id}`} className="group block min-w-40">
                      <span className="flex items-center gap-2 font-medium text-ink group-hover:text-accent">
                        {c.name || <span className="text-muted">No name</span>}
                        <StatusBadge status={c.status} />
                      </span>
                      <span className="tabular text-[13px] text-muted">{c.phone}</span>
                    </Link>
                  </Td>
                  <Td className="whitespace-nowrap">{countryName(c.country)}</Td>
                  <Td>
                    <ConsentBadge status={c.consent_status} suppressed={c.suppressed} />
                  </Td>
                  <Td className="hidden md:table-cell">
                    <div className="flex max-w-56 flex-wrap gap-1">
                      {(c.tags ?? []).slice(0, 3).map((t) => (
                        <TagChip key={t.id} name={t.name} color={t.color} />
                      ))}
                      {(c.tags?.length ?? 0) > 3 ? <span className="text-2xs text-muted">+{(c.tags?.length ?? 0) - 3}</span> : null}
                    </div>
                  </Td>
                  <Td className="hidden lg:table-cell">{c.source ?? "—"}</Td>
                  <Td className="hidden whitespace-nowrap text-[13px] sm:table-cell">{formatDateTime(c.created_at)}</Td>
                </tr>
              ))
            )}
          </tbody>
        </Table>
        {list.data ? (
          <Pagination
            page={list.data.meta.current_page}
            lastPage={list.data.meta.last_page}
            total={total}
            perPage={PER_PAGE}
            onPage={(p) => setParams({ page: String(p) }, false)}
          />
        ) : null}
      </Panel>

      <ContactFormDialog
        open={creating}
        onOpenChange={setCreating}
        onCreated={(c) => {
          qc.invalidateQueries({ queryKey: ["contacts"] });
          router.push(`/contacts/${c.id}`);
        }}
      />
      <ExportDialog open={exporting} onOpenChange={setExporting} filters={filters} total={total} />
      <ConfirmDialog
        open={confirmArchive}
        onOpenChange={setConfirmArchive}
        title={`Archive ${formatNumber(selectionCount)} contacts?`}
        body="Archived contacts are hidden from lists and never included in campaigns. Their history is kept, and you can restore them from the Archived filter."
        confirmLabel="Archive"
        onConfirm={() => bulk.mutateAsync({ action: "archive" })}
      />
    </div>
  );
}

function FilterSelect({
  label,
  value,
  onChange,
  options,
}: {
  label: string;
  value?: string;
  onChange: (v: string | undefined) => void;
  options: [string, string][];
}) {
  return (
    <div className="w-[calc(50%-4px)] sm:w-auto">
      <Select
        aria-label={label}
        value={value ?? ""}
        onChange={(e) => onChange(e.target.value || undefined)}
        className={cn("h-8 text-[13px]", value ? "border-ink/40 bg-canvas font-medium" : "")}
      >
        {options.map(([v, l]) => (
          <option key={v} value={v}>
            {l}
          </option>
        ))}
      </Select>
    </div>
  );
}

function SortTh({ label, field, sort, onSort, className }: { label: string; field: string; sort: string; onSort: (s: string) => void; className?: string }) {
  const active = sort.replace("-", "") === field;
  const desc = sort.startsWith("-");
  return (
    <Th className={className} aria-sort={active ? (desc ? "descending" : "ascending") : "none"}>
      <button type="button" className="inline-flex items-center gap-1 hover:text-ink" onClick={() => onSort(active && !desc ? `-${field}` : field)}>
        {label}
        <i className={cn("bi text-[10px]", active ? (desc ? "bi-caret-down-fill" : "bi-caret-up-fill") : "bi-chevron-expand")} aria-hidden />
      </button>
    </Th>
  );
}

function BulkBar({
  count,
  total,
  pageSelectedAll,
  onSelectAllMatching,
  onClear,
  groups,
  tags,
  busy,
  onAction,
}: {
  count: number;
  total: number;
  pageSelectedAll: boolean;
  onSelectAllMatching: () => void;
  onClear: () => void;
  groups: { id: number; name: string }[];
  tags: { id: number; name: string }[];
  busy: boolean;
  onAction: (a: { action: string; group_id?: number; tag_ids?: number[] }) => void;
}) {
  return (
    <div className="flex flex-wrap items-center gap-2 rounded-[var(--radius-panel)] border border-ink/15 bg-ink px-3 py-2 text-sm text-white">
      <span className="font-medium">{formatNumber(count)} selected</span>
      {pageSelectedAll ? (
        <button className="text-[13px] underline underline-offset-2" onClick={onSelectAllMatching}>
          Select all {formatNumber(total)} matching
        </button>
      ) : null}
      <span className="mx-1 hidden h-4 w-px bg-white/25 sm:block" aria-hidden />
      <select
        aria-label="Add selected to group"
        disabled={busy || groups.length === 0}
        className="h-8 rounded-md bg-white/10 px-2 text-[13px] text-white [&>option]:text-ink"
        value=""
        onChange={(e) => e.target.value && onAction({ action: "add_to_group", group_id: Number(e.target.value) })}
      >
        <option value="">{groups.length ? "Add to group…" : "No groups yet"}</option>
        {groups.map((g) => (
          <option key={g.id} value={g.id}>
            {g.name}
          </option>
        ))}
      </select>
      <select
        aria-label="Tag selected contacts"
        disabled={busy || tags.length === 0}
        className="h-8 rounded-md bg-white/10 px-2 text-[13px] text-white [&>option]:text-ink"
        value=""
        onChange={(e) => e.target.value && onAction({ action: "add_tags", tag_ids: [Number(e.target.value)] })}
      >
        <option value="">{tags.length ? "Add tag…" : "No tags yet"}</option>
        {tags.map((t) => (
          <option key={t.id} value={t.id}>
            {t.name}
          </option>
        ))}
      </select>
      <button className="h-8 rounded-md px-2 text-[13px] hover:bg-white/10" disabled={busy} onClick={() => onAction({ action: "archive" })}>
        <i className="bi bi-archive" aria-hidden /> Archive
      </button>
      <button className="ml-auto h-8 rounded-md px-2 text-[13px] hover:bg-white/10" onClick={onClear}>
        Clear selection
      </button>
    </div>
  );
}
