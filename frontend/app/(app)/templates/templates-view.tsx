"use client";

import { useQuery, useQueryClient } from "@tanstack/react-query";
import Link from "next/link";
import { useState } from "react";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent } from "@/components/ui/dialog";
import { Select } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { Panel } from "@/components/ui/panel";
import { Skeleton } from "@/components/ui/skeleton";
import { EmptyRow, Table, Td, Th } from "@/components/ui/table";
import { CategoryBadge, QualityBadge, TemplateStatusBadge } from "@/components/whatsapp/badges";
import { TemplatePreview } from "@/components/whatsapp/template-preview";
import { errorMessage } from "@/lib/errors";
import { useDebounced } from "@/lib/use-debounced";
import { cn, formatDateTime } from "@/lib/utils";
import { templatesService, whatsappService } from "@/services/whatsapp";
import type { WaTemplate } from "@/types/whatsapp";

const REJECTION: Record<string, string> = {
  INVALID_FORMAT: "The template's format broke a WhatsApp rule (for example, too many variables, or a variable at the start or end).",
  ABUSIVE_CONTENT: "Meta judged the content against its policies.",
  INCORRECT_CATEGORY: "The category didn't match the content (for example, marketing content submitted as utility).",
  TAG_CONTENT_MISMATCH: "The content didn't match the chosen category.",
  SCAM: "Meta flagged the content as a possible scam.",
};

export function TemplatesView() {
  const qc = useQueryClient();
  const [status, setStatus] = useState("");
  const [category, setCategory] = useState("");
  const [search, setSearch] = useState("");
  const q = useDebounced(search);
  const settings = useQuery({ queryKey: ["wa-settings"], queryFn: whatsappService.settings });
  const list = useQuery({ queryKey: ["templates", { status, category, q }], queryFn: () => templatesService.list({ status: status || undefined, category: category || undefined, q: q || undefined }) });
  const [syncing, setSyncing] = useState(false);
  const [open, setOpen] = useState<WaTemplate | null>(null);
  const connected = settings.data?.accounts.some((a) => a.connection_status === "connected");

  const sync = async () => {
    setSyncing(true);
    try {
      const r = await templatesService.sync();
      const failed = r.filter((x) => x.error);
      if (failed.length) toast.error(failed.map((f) => `${f.account}: ${f.error}`).join(" "));
      else toast.success(`Synced ${r.reduce((n, x) => n + (x.synced ?? 0), 0)} templates from Meta.`);
      qc.invalidateQueries({ queryKey: ["templates"] });
      qc.invalidateQueries({ queryKey: ["wa-settings"] });
    } catch (e) {
      toast.error(errorMessage(e));
    } finally {
      setSyncing(false);
    }
  };

  const synced = settings.data?.accounts.map((a) => a.templates_synced_at).filter(Boolean).sort().at(-1);

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-2">
        <Input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search template name" aria-label="Search templates" className="h-9 max-w-64" />
        <Select aria-label="Status" value={status} onChange={(e) => setStatus(e.target.value)} className="h-9 w-40">
          <option value="">All but deleted</option>
          <option value="APPROVED">Approved</option>
          <option value="PENDING">Pending review</option>
          <option value="REJECTED">Rejected</option>
          <option value="PAUSED">Paused</option>
          <option value="DISABLED">Disabled</option>
          <option value="DELETED">Deleted</option>
        </Select>
        <Select aria-label="Category" value={category} onChange={(e) => setCategory(e.target.value)} className="h-9 w-40">
          <option value="">All categories</option>
          <option value="MARKETING">Marketing</option>
          <option value="UTILITY">Utility</option>
          <option value="AUTHENTICATION">Authentication</option>
        </Select>
        <div className="ml-auto flex items-center gap-3">
          {synced ? <span className="hidden text-[13px] text-muted sm:inline">Last synced {formatDateTime(synced)}</span> : null}
          <Button variant="secondary" onClick={sync} disabled={syncing || !connected}>
            <i className={cn("bi bi-arrow-repeat", syncing && "animate-spin")} aria-hidden /> {syncing ? "Syncing…" : "Sync from Meta"}
          </Button>
        </div>
      </div>

      <p className="text-[13px] text-muted">
        Templates are created and approved in WhatsApp Manager. Only approved templates can be used in campaigns. Status changes arrive by webhook and a full sync runs every hour.
      </p>

      <Panel className="overflow-hidden">
        <Table>
          <thead>
            <tr>
              <Th>Template</Th>
              <Th>Category</Th>
              <Th>Status</Th>
              <Th className="hidden md:table-cell">Quality</Th>
              <Th className="hidden lg:table-cell">Variables</Th>
            </tr>
          </thead>
          <tbody>
            {list.isPending ? (
              <tr>
                <Td colSpan={5}>
                  <Skeleton className="h-5" />
                </Td>
              </tr>
            ) : !list.data?.length ? (
              <EmptyRow colSpan={5}>
                {connected ? (
                  "No templates match."
                ) : (
                  <>
                    No WhatsApp number connected.{" "}
                    <Link href="/whatsapp" className="font-medium text-accent hover:underline">
                      Connect one
                    </Link>{" "}
                    to sync its templates.
                  </>
                )}
              </EmptyRow>
            ) : (
              list.data.map((t) => {
                const vars = t.requirements.body_variables.length + t.requirements.header_variables.length + t.requirements.buttons.length + (t.requirements.header && t.requirements.header !== "TEXT" ? 1 : 0);
                return (
                  <tr key={t.id} className="cursor-pointer hover:bg-canvas/70" onClick={() => setOpen(t)}>
                    <Td>
                      <button className="text-left" onClick={() => setOpen(t)}>
                        <span className="block font-medium text-ink">{t.name}</span>
                        <span className="block max-w-md truncate text-[13px] text-muted">
                          {t.language}: {t.body_excerpt || "No body text"}
                        </span>
                      </button>
                    </Td>
                    <Td>
                      <CategoryBadge category={t.category} />
                    </Td>
                    <Td>
                      <TemplateStatusBadge status={t.status} />
                    </Td>
                    <Td className="hidden md:table-cell">
                      <QualityBadge quality={t.quality} />
                    </Td>
                    <Td className="hidden lg:table-cell">{vars ? `${vars} to fill` : "None"}</Td>
                  </tr>
                );
              })
            )}
          </tbody>
        </Table>
      </Panel>

      <TemplateDialog template={open} onClose={() => setOpen(null)} />
    </div>
  );
}

function TemplateDialog({ template, onClose }: { template: WaTemplate | null; onClose: () => void }) {
  const detail = useQuery({ queryKey: ["template", template?.id], queryFn: () => templatesService.get(template!.id), enabled: !!template });
  const r = template?.requirements;
  return (
    <Dialog open={!!template} onOpenChange={(o) => !o && onClose()}>
      <DialogContent title={template?.name ?? ""} description={template ? `${template.language}, ${template.category.toLowerCase()}, last synced ${formatDateTime(template.last_synced_at)}` : undefined} className="max-w-3xl">
        {template && r ? (
          <div className="grid gap-5 md:grid-cols-2">
            <div>{detail.data ? <TemplatePreview components={detail.data.components} /> : <Skeleton className="h-48" />}</div>
            <div className="space-y-4 text-sm">
              <div className="flex flex-wrap gap-2">
                <TemplateStatusBadge status={template.status} />
                <CategoryBadge category={template.category} />
                <QualityBadge quality={template.quality} />
              </div>
              {template.rejected_reason ? (
                <p className="rounded-md bg-danger-soft px-3 py-2 text-[13px] text-danger">
                  Rejected: {REJECTION[template.rejected_reason] ?? template.rejected_reason}. Edit and resubmit it in WhatsApp Manager.
                </p>
              ) : null}
              <div>
                <p className="mb-1 text-[13px] font-medium text-ink-soft">What a campaign must fill in</p>
                <ul className="space-y-1 text-[13px] text-ink-soft">
                  {r.header && r.header !== "TEXT" ? <li>{r.header === "IMAGE" ? "An image" : `A ${r.header.toLowerCase()}`} for the header (https link)</li> : null}
                  {r.header_variables.map((v) => (
                    <li key={`h${v}`}>Header {`{{${v}}}`}</li>
                  ))}
                  {r.body_variables.map((v) => (
                    <li key={`b${v}`}>Body {`{{${v}}}`}</li>
                  ))}
                  {r.buttons.map((b) => (
                    <li key={b.index}>
                      Button &ldquo;{b.text}&rdquo; ({b.type === "url" ? "end of the link" : "coupon code"})
                    </li>
                  ))}
                  {!r.header_variables.length && !r.body_variables.length && !r.buttons.length && (!r.header || r.header === "TEXT") ? <li>Nothing: it sends as written.</li> : null}
                </ul>
                <p className="mt-1 text-2xs text-muted">{r.format === "NAMED" ? "Uses named variables." : "Uses numbered variables."}</p>
              </div>
              {template.category === "MARKETING" ? (
                <p className="rounded-md bg-info-soft px-3 py-2 text-[13px] text-info">
                  Marketing templates are not delivered to US (+1) numbers at present. Campaigns leave those recipients out automatically.
                </p>
              ) : null}
            </div>
          </div>
        ) : null}
      </DialogContent>
    </Dialog>
  );
}
