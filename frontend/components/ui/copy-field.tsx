"use client";

import { useState } from "react";
import { cn } from "@/lib/utils";

/** Read-only value with a copy button (and optional reveal for secrets shown to the admin). */
export function CopyField({ label, value, secret = false }: { label: string; value: string; secret?: boolean }) {
  const [copied, setCopied] = useState(false);
  const [shown, setShown] = useState(!secret);
  const copy = async () => {
    try {
      await navigator.clipboard.writeText(value);
      setCopied(true);
      setTimeout(() => setCopied(false), 1500);
    } catch {
      setShown(true);
    }
  };
  return (
    <div>
      <p className="mb-1 text-[13px] font-medium text-ink-soft">{label}</p>
      <div className="flex items-center gap-1 rounded-[var(--radius-control)] border border-line-strong bg-canvas pl-3">
        <code className={cn("min-w-0 flex-1 truncate py-2 text-[13px]", !shown && "tracking-widest")}>{shown ? value : "••••••••••••••••"}</code>
        {secret ? (
          <button type="button" className="grid h-9 w-9 place-items-center text-muted hover:text-ink" onClick={() => setShown((s) => !s)} aria-label={shown ? `Hide ${label}` : `Show ${label}`}>
            <i className={cn("bi", shown ? "bi-eye-slash" : "bi-eye")} aria-hidden />
          </button>
        ) : null}
        <button type="button" className="grid h-9 w-9 place-items-center text-muted hover:text-ink" onClick={copy} aria-label={`Copy ${label}`}>
          <i className={cn("bi", copied ? "bi-check2 text-accent" : "bi-copy")} aria-hidden />
        </button>
      </div>
    </div>
  );
}
