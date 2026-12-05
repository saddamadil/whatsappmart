"use client";

import { keepPreviousData, useQuery, useQueryClient } from "@tanstack/react-query";
import Link from "next/link";
import { usePathname, useRouter, useSearchParams } from "next/navigation";
import { useEffect, useRef, useState } from "react";
import { toast } from "sonner";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogFooter } from "@/components/ui/dialog";
import { Field, Select, Textarea } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { Segmented } from "@/components/ui/segmented";
import { Skeleton } from "@/components/ui/skeleton";
import { TemplatePreview } from "@/components/whatsapp/template-preview";
import { emptyValues, TemplateValuesForm, toApiValues, type TemplateValues } from "@/components/whatsapp/template-values";
import { ApiError } from "@/lib/api";
import { errorMessage } from "@/lib/errors";
import { useDebounced } from "@/lib/use-debounced";
import { cn, formatNumber } from "@/lib/utils";
import { inboxService } from "@/services/inbox";
import { templatesService } from "@/services/whatsapp";
import type { ConversationRow, Thread, ThreadMessage } from "@/types/inbox";

const FILTERS = [
  { value: "open", label: "Open" },
  { value: "unread", label: "Unread" },
  { value: "closed", label: "Closed" },
] as const;
type Filter = (typeof FILTERS)[number]["value"];

function time(iso: string | null) {
  if (!iso) return "";
  const d = new Date(iso);
  const today = new Date();
  return d.toDateString() === today.toDateString()
    ? d.toLocaleTimeString(undefined, { hour: "2-digit", minute: "2-digit" })
    : d.toLocaleDateString(undefined, { day: "numeric", month: "short" });
}

export function InboxView() {
  const router = useRouter();
  const pathname = usePathname();
  const params = useSearchParams();
  const selected = params.get("c") ? Number(params.get("c")) : null;
  const [filter, setFilter] = useState<Filter>("open");
  const [q, setQ] = useState("");
  const query = useDebounced(q, 300);

  const list = useQuery({
    queryKey: ["conversations", filter, query],
    queryFn: () => inboxService.list({ status: filter === "closed" ? "closed" : "open", unread: filter === "unread" ? "1" : undefined, q: query }),
    placeholderData: keepPreviousData,
    refetchInterval: 5000,
  });
  const open = (id: number | null) => router.replace(id ? `${pathname}?c=${id}` : pathname);

  return (
    <div className="grid h-[calc(100dvh-7.5rem)] min-h-[480px] overflow-hidden rounded-[var(--radius-panel)] border border-line bg-surface md:grid-cols-[320px_minmax(0,1fr)]">
      <aside className={cn("flex min-h-0 flex-col border-line md:border-r", selected && "hidden md:flex")}>
        <div className="space-y-2 border-b border-line p-3">
          <Segmented label="Show" value={filter} options={FILTERS.map((f) => ({ ...f, label: f.value === "unread" && list.data?.meta.counts.unread ? `Unread ${formatNumber(list.data.meta.counts.unread)}` : f.label }))} onChange={setFilter} />
          <Input type="search" placeholder="Search name or number" aria-label="Search conversations" value={q} onChange={(e) => setQ(e.target.value)} className="h-8" />
        </div>
        <ul className="min-h-0 flex-1 divide-y divide-line overflow-y-auto">
          {list.isPending ? (
            <li className="p-3">
              <Skeleton className="h-12" />
            </li>
          ) : !list.data?.data.length ? (
            <li className="p-4 text-[13px] text-muted">
              {filter === "open" && !query ? "No open conversations. When a contact writes to your WhatsApp number, it appears here." : "Nothing here."}
            </li>
          ) : (
            list.data.data.map((c) => <ConversationItem key={c.id} c={c} active={c.id === selected} onClick={() => open(c.id)} />)
          )}
        </ul>
      </aside>
      <section className={cn("min-h-0", !selected && "hidden md:block")}>
        {selected ? (
          <ThreadPane key={selected} id={selected} onBack={() => open(null)} />
        ) : (
          <div className="grid h-full place-items-center p-6 text-center text-[13px] text-muted">Select a conversation to read and reply.</div>
        )}
      </section>
    </div>
  );
}

function ConversationItem({ c, active, onClick }: { c: ConversationRow; active: boolean; onClick: () => void }) {
  return (
    <li>
      <button type="button" onClick={onClick} aria-current={active ? "true" : undefined} className={cn("flex w-full gap-3 px-3 py-2.5 text-left hover:bg-canvas/70", active && "bg-accent-soft/50")}>
        <span className="grid size-9 shrink-0 place-items-center rounded-full bg-canvas text-[13px] font-semibold text-ink-soft ring-1 ring-line">
          {(c.contact.name || c.contact.phone).replace("+", "").slice(0, 1).toUpperCase()}
        </span>
        <span className="min-w-0 flex-1">
          <span className="flex items-baseline justify-between gap-2">
            <span className={cn("truncate text-sm", c.unread_count ? "font-semibold text-ink" : "text-ink")}>{c.contact.name || c.contact.phone}</span>
            <span className="shrink-0 text-2xs text-muted">{time(c.last_message_at)}</span>
          </span>
          <span className="flex items-center justify-between gap-2">
            <span className="truncate text-[13px] text-muted">
              {c.last_direction === "outbound" ? "You: " : ""}
              {c.last_message || "Media"}
            </span>
            {c.unread_count ? <span className="tabular grid h-5 min-w-5 shrink-0 place-items-center rounded-full bg-accent px-1.5 text-2xs font-semibold text-white">{c.unread_count}</span> : null}
          </span>
        </span>
      </button>
    </li>
  );
}

function ThreadPane({ id, onBack }: { id: number; onBack: () => void }) {
  const qc = useQueryClient();
  const thread = useQuery({ queryKey: ["thread", id], queryFn: () => inboxService.thread(id), refetchInterval: 4000 });
  const bottom = useRef<HTMLDivElement>(null);
  const count = thread.data?.messages.length ?? 0;
  const [templateOpen, setTemplateOpen] = useState(false);

  useEffect(() => {
    bottom.current?.scrollIntoView({ block: "end" });
    qc.invalidateQueries({ queryKey: ["conversations"] });
  }, [count, qc]);

  if (thread.isError) return <p className="p-5 text-sm text-danger">{errorMessage(thread.error)}</p>;
  if (!thread.data) return <Skeleton className="m-4 h-40" />;
  const t = thread.data;

  const toggle = async () => {
    try {
      await inboxService.setStatus(t.id, t.status === "open" ? "closed" : "open");
      qc.invalidateQueries({ queryKey: ["thread", id] });
      qc.invalidateQueries({ queryKey: ["conversations"] });
    } catch (e) {
      toast.error(errorMessage(e));
    }
  };

  return (
    <div className="flex h-full min-h-0 flex-col">
      <header className="flex flex-wrap items-center gap-3 border-b border-line px-4 py-2.5">
        <Button variant="ghost" size="icon" className="md:hidden" aria-label="Back to conversations" onClick={onBack}>
          <i className="bi bi-arrow-left" aria-hidden />
        </Button>
        <div className="min-w-0 flex-1">
          <Link href={`/contacts/${t.contact.id}`} className="block truncate text-sm font-semibold text-ink hover:text-accent">
            {t.contact.name || t.contact.phone}
          </Link>
          <p className="tabular truncate text-2xs text-muted">
            {t.contact.phone}
            {t.contact.company ? `, ${t.contact.company}` : ""}
            {t.contact.city ? `, ${t.contact.city}` : ""}
          </p>
        </div>
        {t.contact.consent === "opted_out" || t.contact.suppressed ? <Badge tone="danger">Opted out</Badge> : t.contact.consent === "opted_in" ? <Badge tone="success">Opted in</Badge> : <Badge>No opt-in recorded</Badge>}
        <Button variant="secondary" size="sm" onClick={toggle}>
          {t.status === "open" ? (
            <>
              <i className="bi bi-check2-circle" aria-hidden /> Mark done
            </>
          ) : (
            "Reopen"
          )}
        </Button>
      </header>

      <div className="min-h-0 flex-1 overflow-y-auto bg-[#efeae2] px-3 py-4 sm:px-6">
        {t.has_older ? <p className="mb-3 text-center text-2xs text-muted">Showing the latest 100 messages.</p> : null}
        <ol className="space-y-2">
          {t.messages.map((m, i) => (
            <Bubble key={m.key} m={m} showDay={i === 0 || new Date(t.messages[i - 1].at).toDateString() !== new Date(m.at).toDateString()} />
          ))}
        </ol>
        <div ref={bottom} />
      </div>

      <Composer thread={t} onTemplate={() => setTemplateOpen(true)} />
      <TemplateReplyDialog thread={t} open={templateOpen} onOpenChange={setTemplateOpen} />
    </div>
  );
}

const TICKS: Record<string, { icon: string; label: string; cls?: string }> = {
  accepted: { icon: "bi-clock", label: "Sending" },
  sent: { icon: "bi-check2", label: "Sent" },
  delivered: { icon: "bi-check2-all", label: "Delivered" },
  read: { icon: "bi-check2-all", label: "Read", cls: "text-[#53bdeb]" },
  failed: { icon: "bi-exclamation-circle", label: "Not delivered", cls: "text-danger" },
};

function Bubble({ m, showDay }: { m: ThreadMessage; showDay: boolean }) {
  const out = m.direction === "outbound";
  const tick = out && m.status ? TICKS[m.status] : null;
  return (
    <li>
      {showDay ? (
        <p className="my-3 text-center">
          <span className="rounded-md bg-white/80 px-2 py-0.5 text-2xs text-muted shadow-sm">{new Date(m.at).toLocaleDateString(undefined, { weekday: "short", day: "numeric", month: "short" })}</span>
        </p>
      ) : null}
      <div className={cn("flex", out ? "justify-end" : "justify-start")}>
        <div className={cn("max-w-[80%] rounded-lg px-3 py-1.5 text-[14px] leading-snug text-[#111b21] shadow-sm", out ? "rounded-tr-none bg-[#d9fdd3]" : "rounded-tl-none bg-white")}>
          {m.kind !== "inbox" ? (
            <p className="mb-0.5 text-2xs font-medium text-accent">
              {m.kind === "test" ? "Test message" : m.media?.campaign ? `Campaign: ${m.media.campaign}` : "Campaign"}
              {m.media?.mock ? " (mock)" : ""}
            </p>
          ) : m.type === "template" ? (
            <p className="mb-0.5 text-2xs font-medium text-accent">Template: {m.media?.template}</p>
          ) : null}
          {m.content ? <p className="whitespace-pre-wrap break-words">{m.content}</p> : <p className="italic text-[#667781]">{m.type} message</p>}
          {m.type !== "text" && m.media?.url ? <p className="text-2xs text-[#667781]">Attachment received</p> : null}
          <p className="mt-0.5 flex items-center justify-end gap-1 text-[11px] text-[#667781]">
            {new Date(m.at).toLocaleTimeString(undefined, { hour: "2-digit", minute: "2-digit" })}
            {tick ? <i className={cn("bi", tick.icon, tick.cls)} aria-label={tick.label} title={m.error ?? tick.label} /> : null}
          </p>
          {m.status === "failed" && m.error ? <p className="text-2xs text-danger">{m.error}</p> : null}
        </div>
      </div>
    </li>
  );
}

function Composer({ thread, onTemplate }: { thread: Thread; onTemplate: () => void }) {
  const qc = useQueryClient();
  const [text, setText] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const send = async () => {
    if (!text.trim()) return;
    setBusy(true);
    setError(null);
    try {
      await inboxService.replyText(thread.id, text);
      setText("");
      qc.invalidateQueries({ queryKey: ["thread", thread.id] });
    } catch (e) {
      setError(e instanceof ApiError ? (e.errors.text?.[0] ?? e.message) : errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  if (!thread.window_open) {
    return (
      <div className="flex flex-wrap items-center justify-between gap-3 border-t border-line px-4 py-3">
        <p className="text-[13px] text-muted">
          {thread.last_inbound_at ? "More than 24 hours since this customer last wrote, so WhatsApp only allows an approved template." : "This customer hasn't written yet, so WhatsApp only allows an approved template."}
        </p>
        <Button size="sm" onClick={onTemplate}>
          <i className="bi bi-file-earmark-text" aria-hidden /> Send a template
        </Button>
      </div>
    );
  }

  return (
    <div className="border-t border-line px-3 py-2.5">
      <div className="flex items-end gap-2">
        <Textarea
          aria-label="Reply"
          placeholder="Write a reply"
          value={text}
          rows={1}
          maxLength={4096}
          onChange={(e) => setText(e.target.value)}
          onKeyDown={(e) => {
            if (e.key === "Enter" && !e.shiftKey) {
              e.preventDefault();
              send();
            }
          }}
          className="max-h-40 min-h-10 resize-none"
        />
        <Button onClick={send} disabled={busy || !text.trim()} aria-label="Send reply">
          <i className="bi bi-send" aria-hidden />
        </Button>
      </div>
      <p className={cn("mt-1 text-2xs", error ? "text-danger" : "text-muted")}>
        {error ?? (
          <>
            Reply window open until {thread.window_closes_at ? new Date(thread.window_closes_at).toLocaleString(undefined, { weekday: "short", hour: "2-digit", minute: "2-digit" }) : "–"}. Enter sends, Shift+Enter adds a line.{" "}
            <button type="button" className="font-medium text-accent hover:underline" onClick={onTemplate}>
              Send a template instead
            </button>
          </>
        )}
      </p>
    </div>
  );
}

function TemplateReplyDialog({ thread, open, onOpenChange }: { thread: Thread; open: boolean; onOpenChange: (o: boolean) => void }) {
  const qc = useQueryClient();
  const templates = useQuery({
    queryKey: ["templates", "approved", thread.whatsapp_account_id],
    queryFn: () => templatesService.list({ status: "APPROVED", whatsapp_account_id: thread.whatsapp_account_id }),
    enabled: open,
  });
  const [templateId, setTemplateId] = useState<number | null>(null);
  const [values, setValues] = useState<TemplateValues>(emptyValues());
  const [errors, setErrors] = useState<string[]>([]);
  const [busy, setBusy] = useState(false);
  const detail = useQuery({ queryKey: ["template", templateId], queryFn: () => templatesService.get(templateId!), enabled: !!templateId });
  const blocked = thread.contact.consent === "opted_out" || thread.contact.suppressed;

  const send = async () => {
    if (!detail.data) return;
    setBusy(true);
    setErrors([]);
    try {
      await inboxService.replyTemplate(thread.id, detail.data.id, toApiValues(detail.data.requirements, values));
      toast.success("Template sent.");
      qc.invalidateQueries({ queryKey: ["thread", thread.id] });
      onOpenChange(false);
      setValues(emptyValues());
    } catch (e) {
      setErrors(e instanceof ApiError ? Object.values(e.errors).flat().concat(Object.keys(e.errors).length ? [] : [e.message]) : [errorMessage(e)]);
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent title="Send a template" description={`To ${thread.contact.name || thread.contact.phone}. Only approved templates can start or restart a conversation.`} className="max-w-3xl">
        {blocked ? (
          <p className="rounded-[var(--radius-control)] bg-danger-soft p-3 text-[13px] text-danger">This contact opted out or is suppressed, so templates can&apos;t be sent to them.</p>
        ) : (
          <div className="grid gap-4 md:grid-cols-2">
            <div className="space-y-3">
              <Field id="tr-template" label="Template">
                <Select id="tr-template" value={templateId ?? ""} onChange={(e) => { setTemplateId(Number(e.target.value) || null); setValues(emptyValues()); setErrors([]); }}>
                  <option value="">Choose a template</option>
                  {(templates.data ?? []).map((t) => (
                    <option key={t.id} value={t.id}>
                      {t.name} ({t.language}, {t.category.toLowerCase()})
                    </option>
                  ))}
                </Select>
              </Field>
              {detail.data ? <TemplateValuesForm req={detail.data.requirements} values={values} onChange={(v) => { setValues(v); setErrors([]); }} /> : null}
              {errors.length ? (
                <ul className="space-y-1 text-[13px] text-danger">
                  {errors.map((m) => (
                    <li key={m}>{m}</li>
                  ))}
                </ul>
              ) : null}
            </div>
            <div>{detail.data ? <TemplatePreview components={detail.data.components} values={{ header: values.header, body: values.body, mediaLink: values.mediaLink || undefined }} /> : null}</div>
          </div>
        )}
        <DialogFooter>
          <Button variant="secondary" onClick={() => onOpenChange(false)}>
            Cancel
          </Button>
          <Button onClick={send} disabled={blocked || busy || !detail.data}>
            {busy ? "Sending…" : "Send template"}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
