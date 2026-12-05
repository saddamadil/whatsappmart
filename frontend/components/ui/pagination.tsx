"use client";

import { formatNumber } from "@/lib/utils";
import { Button } from "./button";

export function Pagination({
  page,
  lastPage,
  total,
  perPage,
  onPage,
}: {
  page: number;
  lastPage: number;
  total: number;
  perPage: number;
  onPage: (p: number) => void;
}) {
  const from = total === 0 ? 0 : (page - 1) * perPage + 1;
  const to = Math.min(page * perPage, total);
  return (
    <div className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-[13px] text-muted">
      <span className="tabular">
        {formatNumber(from)}–{formatNumber(to)} of {formatNumber(total)}
      </span>
      <div className="flex items-center gap-1">
        <Button variant="secondary" size="sm" disabled={page <= 1} onClick={() => onPage(page - 1)} aria-label="Previous page">
          <i className="bi bi-chevron-left" aria-hidden />
        </Button>
        <span className="tabular px-2">
          Page {formatNumber(page)} of {formatNumber(Math.max(1, lastPage))}
        </span>
        <Button variant="secondary" size="sm" disabled={page >= lastPage} onClick={() => onPage(page + 1)} aria-label="Next page">
          <i className="bi bi-chevron-right" aria-hidden />
        </Button>
      </div>
    </div>
  );
}
