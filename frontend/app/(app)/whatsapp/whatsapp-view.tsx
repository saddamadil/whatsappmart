"use client";

import { useQuery, useQueryClient } from "@tanstack/react-query";
import Link from "next/link";
import { useState } from "react";
import { toast } from "sonner";
import { CountrySelect } from "@/components/contacts/country-select";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { ConfirmDialog } from "@/components/ui/confirm";
import { CopyField } from "@/components/ui/copy-field";
import { Dialog, DialogContent, DialogFooter } from "@/components/ui/dialog";
import { Field, Select } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { Panel, PanelHeader } from "@/components/ui/panel";
import { Skeleton } from "@/components/ui/skeleton";
import { limitLabel, QualityBadge } from "@/components/whatsapp/badges";
import { TemplatePreview } from "@/components/whatsapp/template-preview";
import { emptyValues, TemplateValuesForm, toApiValues, type TemplateValues } from "@/components/whatsapp/template-values";
import { ApiError } from "@/lib/api";
import { errorMessage } from "@/lib/errors";
import { cn, formatDateTime } from "@/lib/utils";
import { templatesService, whatsappService } from "@/services/whatsapp";
import type { WaAccount, WaSettings } from "@/types/whatsapp";

export function WhatsAppView() {
  const q = useQuery({ queryKey: ["wa-settings"], queryFn: whatsappService.settings });
  if (q.isPending) return <Skeleton className="h-64 w-full" />;
  if (q.isError) return <Panel className="p-5 text-sm">{errorMessage(q.error)}</Panel>;
  const s = q.data;
  const connected = s.accounts.filter((a) => a.connection_status !== "disconnected");
  const missing = Object.entries(s.configuration).filter(([, ok]) => !ok).map(([k]) => k);

  return (
    <div className="space-y-4">
      {s.mode === "mock" ? (
        <div className="flex gap-3 rounded-[var(--radius-panel)] border border-warn/30 bg-warn-soft px-4 py-3 text-sm text-warn" role="status">
          <i className="bi bi-cone-striped mt-0.5" aria-hidden />
          <p>
            <span className="font-semibold">Mock mode.</span> Nothing is sent to WhatsApp: the server answers with sample data, and mock messages are left out of every
            report. To go live, set <code className="rounded bg-white/60 px-1">WHATSAPP_HTTP_FAKE=false</code> in the server .env and restart.
          </p>
        </div>
      ) : null}

      {missing.length ? <ConfigMissing missing={missing} /> : null}

      {connected.map((a) => (
        <AccountCard key={a.id} account={a} />
      ))}

      {connected.length === 0 ? <ConnectSteps settings={s} disabled={missing.length > 0} /> : <WebhookPanel settings={s} />}

      <Coexistence />
    </div>
  );
}

const ENV_NAMES: Record<string, string> = {
  graph_version: "WHATSAPP_GRAPH_VERSION (e.g. v27.0)",
  app_secret: "META_APP_SECRET (App settings > Basic > App secret)",
  verify_token: "WHATSAPP_VERIFY_TOKEN (any long random text)",
  app_id: "META_APP_ID (App settings > Basic > App ID), used to check token expiry and permissions",
};

function ConfigMissing({ missing }: { missing: string[] }) {
  return (
    <Panel className="border-danger/30">
      <PanelHeader title="Server settings needed first" description="Add these to the .env file on the server, then run infrastructure/scripts/deploy.sh." />
      <ul className="space-y-1 p-4 text-sm">
        {missing.map((m) => (
          <li key={m} className="flex gap-2">
            <i className="bi bi-x-circle text-danger" aria-hidden />
            <code className="text-[13px]">{ENV_NAMES[m] ?? m}</code>
          </li>
        ))}
      </ul>
    </Panel>
  );
}

function ConnectSteps({ settings, disabled }: { settings: WaSettings; disabled: boolean }) {
  const qc = useQueryClient();
  const [waba, setWaba] = useState("");
  const [phoneId, setPhoneId] = useState("");
  const [token, setToken] = useState("");
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [busy, setBusy] = useState(false);

  const connect = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setErrors({});
    try {
      const a = await whatsappService.connect({ waba_id: waba.trim(), phone_number_id: phoneId.trim(), access_token: token.trim() });
      toast.success(`${a.display_phone ?? "Number"} connected. ${a.templates.total} templates synced.`);
      setToken("");
      qc.invalidateQueries({ queryKey: ["wa-settings"] });
      qc.invalidateQueries({ queryKey: ["templates"] });
      qc.invalidateQueries({ queryKey: ["dashboard"] });
    } catch (err) {
      if (err instanceof ApiError && Object.keys(err.errors).length) setErrors(err.errors);
      else toast.error(errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Panel>
      <PanelHeader title="Connect your WhatsApp number" description="Three steps. Your access token is checked with Meta, then stored encrypted; it is never shown again." />
      <ol className="divide-y divide-line">
        <Step n={1} title="Prepare the Meta app">
          <ul className="list-disc space-y-1 pl-5 text-[13px] text-ink-soft">
            <li>In Meta for Developers, create a new Business app and add the WhatsApp product.</li>
            <li>Add and verify your phone number in WhatsApp &gt; API Setup, and add a payment method.</li>
            <li>
              In Business settings &gt; System users, create an Admin system user, assign it the app and the WhatsApp account, and generate a token that never expires with{" "}
              <code>whatsapp_business_messaging</code> and <code>whatsapp_business_management</code>.
            </li>
          </ul>
        </Step>
        <Step n={2} title="Point Meta's webhook at this server">
          <div className="grid gap-3 sm:grid-cols-2">
            <CopyField label="Callback URL" value={settings.webhook_url} />
            {settings.verify_token ? <CopyField label="Verify token" value={settings.verify_token} secret /> : <p className="text-[13px] text-danger">Set WHATSAPP_VERIFY_TOKEN first.</p>}
          </div>
          <p className="mt-2 text-[13px] text-muted">In WhatsApp &gt; Configuration, paste both, click Verify and save, then subscribe to these fields:</p>
          <ul className="mt-1.5 flex flex-wrap gap-1.5">
            {settings.webhook_fields.map((f) => (
              <li key={f}>
                <code className="rounded bg-canvas px-1.5 py-0.5 text-[12px] ring-1 ring-line">{f}</code>
              </li>
            ))}
          </ul>
        </Step>
        <Step n={3} title="Enter the IDs and token">
          <form onSubmit={connect} className="grid gap-3 sm:grid-cols-2" noValidate>
            <Field id="c-waba" label="WhatsApp Business Account ID" error={errors.waba_id?.[0]}>
              <Input id="c-waba" inputMode="numeric" value={waba} onChange={(e) => setWaba(e.target.value)} aria-invalid={!!errors.waba_id} />
            </Field>
            <Field id="c-phone" label="Phone number ID" hint="Not the phone number itself" error={errors.phone_number_id?.[0]}>
              <Input id="c-phone" inputMode="numeric" value={phoneId} onChange={(e) => setPhoneId(e.target.value)} aria-invalid={!!errors.phone_number_id} />
            </Field>
            <Field id="c-token" label="System user access token" className="sm:col-span-2" error={errors.access_token?.[0]}>
              <Input id="c-token" type="password" autoComplete="off" value={token} onChange={(e) => setToken(e.target.value)} aria-invalid={!!errors.access_token} />
            </Field>
            <div className="sm:col-span-2">
              <Button type="submit" disabled={disabled || busy || !waba || !phoneId || !token}>
                {busy ? "Checking with Meta…" : "Connect number"}
              </Button>
            </div>
          </form>
        </Step>
      </ol>
    </Panel>
  );
}

function Step({ n, title, children }: { n: number; title: string; children: React.ReactNode }) {
  return (
    <li className="flex gap-3 px-4 py-4">
      <span className="grid h-6 w-6 shrink-0 place-items-center rounded-full bg-ink text-2xs font-semibold text-white" aria-hidden>
        {n}
      </span>
      <div className="min-w-0 flex-1">
        <p className="mb-2 text-sm font-medium text-ink">{title}</p>
        {children}
      </div>
    </li>
  );
}

function WebhookPanel({ settings }: { settings: WaSettings }) {
  const [open, setOpen] = useState(false);
  return (
    <Panel>
      <button type="button" className="flex w-full items-center justify-between px-4 py-3 text-left" onClick={() => setOpen((o) => !o)} aria-expanded={open}>
        <span>
          <span className="block text-sm font-semibold">Webhook settings</span>
          <span className="block text-[13px] text-muted">Where Meta sends delivery updates and replies</span>
        </span>
        <i className={cn("bi text-muted", open ? "bi-chevron-up" : "bi-chevron-down")} aria-hidden />
      </button>
      {open ? (
        <div className="grid gap-3 border-t border-line p-4 sm:grid-cols-2">
          <CopyField label="Callback URL" value={settings.webhook_url} />
          {settings.verify_token ? <CopyField label="Verify token" value={settings.verify_token} secret /> : null}
          <p className="text-[13px] text-muted sm:col-span-2">Subscribed fields: {settings.webhook_fields.join(", ")}</p>
        </div>
      ) : null}
    </Panel>
  );
}

function AccountCard({ account: a }: { account: WaAccount }) {
  const qc = useQueryClient();
  const [busy, setBusy] = useState(false);
  const [testing, setTesting] = useState(false);
  const [replacing, setReplacing] = useState(false);
  const [disconnecting, setDisconnecting] = useState(false);
  const [mps, setMps] = useState(String(a.throughput_mps));
  const update = (acc: WaAccount) => {
    qc.setQueryData<WaSettings>(["wa-settings"], (s) => (s ? { ...s, accounts: s.accounts.map((x) => (x.id === acc.id ? acc : x)) } : s));
    qc.invalidateQueries({ queryKey: ["templates"] });
    qc.invalidateQueries({ queryKey: ["dashboard"] });
  };
  const refresh = async () => {
    setBusy(true);
    try {
      update(await whatsappService.refresh(a.id));
      toast.success("Status and templates refreshed from Meta.");
    } catch (e) {
      toast.error(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };
  const saveMps = async () => {
    try {
      update(await whatsappService.update(a.id, { throughput_mps: Number(mps) }));
      toast.success("Sending speed saved.");
    } catch (e) {
      toast.error(e instanceof ApiError ? (e.errors.throughput_mps?.[0] ?? e.message) : errorMessage(e));
    }
  };

  const health = { available: ["success", "Can send"], limited: ["warn", "Limited"], blocked: ["danger", "Blocked"], unknown: ["neutral", "Not checked"] } as const;
  const [tone, label] = health[a.health_status];

  return (
    <Panel>
      <div className="flex flex-wrap items-start justify-between gap-3 border-b border-line px-4 py-3">
        <div>
          <p className="flex flex-wrap items-center gap-2 text-base font-semibold">
            <i className="bi bi-whatsapp text-accent" aria-hidden />
            {a.display_phone ?? a.phone_number_id}
            <Badge tone={a.connection_status === "connected" ? "success" : "danger"}>{a.connection_status === "connected" ? "Connected" : "Needs attention"}</Badge>
            <Badge tone={tone}>{label}</Badge>
            <QualityBadge quality={a.quality_rating} />
            {a.is_coexistence ? <Badge tone="info">Shared with Business app</Badge> : null}
          </p>
          <p className="text-[13px] text-muted">
            {a.verified_name ?? "Display name not set"}
            {a.business_name ? `, ${a.business_name}` : ""}. Checked {formatDateTime(a.last_health_check_at)}.
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          <Button variant="secondary" size="sm" onClick={refresh} disabled={busy}>
            <i className={cn("bi bi-arrow-repeat", busy && "animate-spin")} aria-hidden /> Refresh
          </Button>
          <Button size="sm" onClick={() => setTesting(true)} disabled={a.connection_status !== "connected" || a.templates.approved === 0}>
            <i className="bi bi-send" aria-hidden /> Send a test
          </Button>
        </div>
      </div>

      {a.last_error ? (
        <p role="alert" className="mx-4 mt-3 rounded-md bg-danger-soft px-3 py-2 text-[13px] text-danger">
          {a.last_error}
        </p>
      ) : null}
      {a.health_issues.length ? (
        <ul className="mx-4 mt-3 space-y-1 rounded-md bg-warn-soft px-3 py-2 text-[13px] text-warn">
          {a.health_issues.map((h, i) => (
            <li key={i}>
              {h.entity_type?.toLowerCase()} is {h.can_send_message?.toLowerCase()}: {h.errors.join(" ") || "see WhatsApp Manager"}
            </li>
          ))}
        </ul>
      ) : null}

      <dl className="grid gap-px bg-line sm:grid-cols-2 lg:grid-cols-4">
        <Fact label="Messaging limit" value={limitLabel(a.messaging_limit)} hint="Unique people you can start conversations with, set by Meta" />
        <Fact label="Number status" value={a.number_status ?? "Unknown"} hint={`Display name: ${a.name_status?.toLowerCase().replaceAll("_", " ") ?? "unknown"}`} />
        <Fact
          label="Templates"
          value={`${a.templates.approved} approved`}
          hint={`${a.templates.pending} pending, ${a.templates.rejected} rejected`}
          action={
            <Link href="/templates" className="text-[13px] font-medium text-accent hover:underline">
              View
            </Link>
          }
        />
        <Fact
          label="Access token"
          value={!a.token ? "Missing" : a.token.never_expires ? "Never expires" : `Expires ${formatDateTime(a.token.expires_at)}`}
          hint={a.token?.validated_at ? `Checked ${formatDateTime(a.token.validated_at)}` : undefined}
          action={
            <button className="text-[13px] font-medium text-accent hover:underline" onClick={() => setReplacing(true)}>
              Replace
            </button>
          }
        />
      </dl>

      <div className="flex flex-wrap items-end justify-between gap-4 border-t border-line px-4 py-3">
        <Field id={`mps-${a.id}`} label="Campaign sending speed (messages per second)" hint={`Meta allows up to ${a.throughput_cap} for this number. Start low; raise it as quality stays high.`}>
          <div className="flex gap-2">
            <Input id={`mps-${a.id}`} type="number" min={1} max={a.throughput_cap} value={mps} onChange={(e) => setMps(e.target.value)} className="h-9 w-24" />
            <Button variant="secondary" size="md" onClick={saveMps} disabled={Number(mps) === a.throughput_mps}>
              Save
            </Button>
          </div>
        </Field>
        <button className="text-[13px] text-muted hover:text-danger" onClick={() => setDisconnecting(true)}>
          Disconnect this number
        </button>
      </div>

      <TestDialog account={a} open={testing} onOpenChange={setTesting} />
      <ReplaceTokenDialog account={a} open={replacing} onOpenChange={setReplacing} onDone={update} />
      <ConfirmDialog
        open={disconnecting}
        onOpenChange={setDisconnecting}
        title="Disconnect this number?"
        body="The stored access token is deleted and no campaign can send from this number. Messages, inbox history and campaign reports are kept. You can connect again later."
        confirmLabel="Disconnect"
        onConfirm={async () => {
          try {
            await whatsappService.disconnect(a.id);
            qc.invalidateQueries({ queryKey: ["wa-settings"] });
            toast.success("Number disconnected.");
          } catch (e) {
            toast.error(errorMessage(e));
          }
        }}
      />
    </Panel>
  );
}

function Fact({ label, value, hint, action }: { label: string; value: string; hint?: string; action?: React.ReactNode }) {
  return (
    <div className="bg-surface px-4 py-3">
      <dt className="flex items-center justify-between text-[13px] text-muted">
        {label}
        {action}
      </dt>
      <dd className="mt-0.5 text-sm font-semibold text-ink">{value}</dd>
      {hint ? <dd className="text-2xs text-muted">{hint}</dd> : null}
    </div>
  );
}

function ReplaceTokenDialog({ account, open, onOpenChange, onDone }: { account: WaAccount; open: boolean; onOpenChange: (o: boolean) => void; onDone: (a: WaAccount) => void }) {
  const [token, setToken] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent title="Replace access token" description="The new token is checked with Meta before the old one is replaced.">
        <form
          onSubmit={async (e) => {
            e.preventDefault();
            setBusy(true);
            setError(null);
            try {
              onDone(await whatsappService.replaceToken(account.id, token.trim()));
              setToken("");
              onOpenChange(false);
              toast.success("Token replaced.");
            } catch (err) {
              setError(err instanceof ApiError ? (err.errors.access_token?.[0] ?? err.message) : errorMessage(err));
            } finally {
              setBusy(false);
            }
          }}
        >
          <Field id="rt-token" label="New system user token" error={error ?? undefined}>
            <Input id="rt-token" type="password" autoComplete="off" value={token} onChange={(e) => setToken(e.target.value)} aria-invalid={!!error} />
          </Field>
          <DialogFooter>
            <Button type="button" variant="secondary" onClick={() => onOpenChange(false)}>
              Cancel
            </Button>
            <Button type="submit" disabled={busy || token.length < 20}>
              {busy ? "Checking…" : "Replace token"}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}

const STEPS = ["accepted", "sent", "delivered", "read"] as const;

function TestDialog({ account, open, onOpenChange }: { account: WaAccount; open: boolean; onOpenChange: (o: boolean) => void }) {
  const templates = useQuery({ queryKey: ["templates", { status: "APPROVED", account: account.id }], queryFn: () => templatesService.list({ status: "APPROVED", whatsapp_account_id: account.id }), enabled: open });
  const [templateId, setTemplateId] = useState<number | null>(null);
  const [to, setTo] = useState("");
  const [region, setRegion] = useState(process.env.NEXT_PUBLIC_DEFAULT_REGION || "US");
  const [values, setValues] = useState<TemplateValues>(emptyValues());
  const [errors, setErrors] = useState<string[]>([]);
  const [sent, setSent] = useState<{ id: number; transport: string } | null>(null);
  const [busy, setBusy] = useState(false);

  const template = templates.data?.find((t) => t.id === templateId) ?? templates.data?.[0];
  const detail = useQuery({ queryKey: ["template", template?.id], queryFn: () => templatesService.get(template!.id), enabled: open && !!template });
  const status = useQuery({
    queryKey: ["test-status", sent?.id],
    queryFn: () => whatsappService.testStatus(sent!.id),
    enabled: !!sent && sent.transport === "live",
    refetchInterval: (q) => (q.state.data && ["read", "failed"].includes(q.state.data.status) ? false : 2000),
  });

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!template) return;
    setBusy(true);
    setErrors([]);
    try {
      const r = await whatsappService.sendTest({ whatsapp_account_id: account.id, template_id: template.id, to, region, values: toApiValues(template.requirements, values) });
      setSent({ id: r.message_id, transport: r.transport });
    } catch (err) {
      setErrors(err instanceof ApiError && Object.keys(err.errors).length ? Object.values(err.errors).flat() : [errorMessage(err)]);
    } finally {
      setBusy(false);
    }
  };

  const current = status.data?.status ?? "accepted";
  return (
    <Dialog
      open={open}
      onOpenChange={(o) => {
        onOpenChange(o);
        if (!o) {
          setSent(null);
          setErrors([]);
        }
      }}
    >
      <DialogContent title="Send a test message" description="Send an approved template to a number you own, and watch its delivery status arrive by webhook." className="max-w-3xl">
        {sent ? (
          <div className="space-y-4">
            {sent.transport === "mock" ? (
              <p className="rounded-md bg-warn-soft px-3 py-2 text-[13px] text-warn">Mock mode: the request was answered by the server&apos;s mock. No message was sent and no delivery updates will arrive.</p>
            ) : status.data?.status === "failed" ? (
              <p role="alert" className="rounded-md bg-danger-soft px-3 py-2 text-[13px] text-danger">
                Failed{status.data.error_code ? ` (code ${status.data.error_code})` : ""}: {status.data.error_message}
              </p>
            ) : (
              <ol className="flex flex-wrap items-center gap-2 text-sm" aria-label="Delivery progress">
                {STEPS.map((st, i) => {
                  const reached = STEPS.indexOf(current as (typeof STEPS)[number]) >= i;
                  return (
                    <li key={st} className="flex items-center gap-2">
                      <span className={cn("grid h-6 w-6 place-items-center rounded-full text-2xs", reached ? "bg-accent text-white" : "border border-line-strong text-muted")}>
                        {reached ? <i className="bi bi-check-lg" aria-hidden /> : i + 1}
                      </span>
                      <span className={reached ? "font-medium" : "text-muted"}>{st === "accepted" ? "Accepted by Meta" : st.charAt(0).toUpperCase() + st.slice(1)}</span>
                      {i < STEPS.length - 1 ? <span className="h-px w-5 bg-line-strong" aria-hidden /> : null}
                    </li>
                  );
                })}
              </ol>
            )}
            <p className="text-[13px] text-muted">
              {sent.transport === "live" ? "Updates appear as Meta's webhooks arrive. If nothing moves past Accepted, check the webhook settings." : null}
            </p>
            <DialogFooter>
              <Button variant="secondary" onClick={() => setSent(null)}>
                Send another
              </Button>
              <Button onClick={() => onOpenChange(false)}>Done</Button>
            </DialogFooter>
          </div>
        ) : (
          <form onSubmit={submit} className="grid gap-4 md:grid-cols-2" noValidate>
            <div className="space-y-3">
              <Field id="t-template" label="Template">
                <Select
                  id="t-template"
                  value={template?.id ?? ""}
                  onChange={(e) => {
                    setTemplateId(Number(e.target.value));
                    setValues(emptyValues());
                  }}
                >
                  {(templates.data ?? []).map((t) => (
                    <option key={t.id} value={t.id}>
                      {t.name} ({t.language}, {t.category.toLowerCase()})
                    </option>
                  ))}
                </Select>
              </Field>
              <div className="grid grid-cols-[1fr_1.2fr] gap-2">
                <Field id="t-region" label="Country">
                  <CountrySelect id="t-region" value={region} onChange={setRegion} />
                </Field>
                <Field id="t-to" label="Your WhatsApp number">
                  <Input id="t-to" inputMode="tel" value={to} onChange={(e) => setTo(e.target.value)} />
                </Field>
              </div>
              {template ? (
                <TemplateValuesForm
                  req={template.requirements}
                  values={values}
                  onChange={(v) => {
                    setValues(v);
                    setErrors([]);
                  }}
                />
              ) : null}
              {template?.category === "MARKETING" && /^\+?1/.test(to.replace(/[^\d+]/g, "")) && region === "US" ? (
                <p className="rounded-md bg-warn-soft px-3 py-2 text-[13px] text-warn">Meta currently doesn&apos;t deliver marketing templates to US numbers. Use a utility template for this test.</p>
              ) : null}
              {errors.length ? (
                <ul role="alert" className="space-y-1 rounded-md bg-danger-soft px-3 py-2 text-[13px] text-danger">
                  {errors.map((e) => (
                    <li key={e}>{e}</li>
                  ))}
                </ul>
              ) : null}
            </div>
            <div>
              <p className="mb-1.5 text-[13px] font-medium text-ink-soft">Preview</p>
              {detail.data ? (
                <TemplatePreview
                  components={detail.data.components}
                  values={{
                    header: template?.requirements.format === "NAMED" ? values.header : template?.requirements.header_variables.map((v) => values.header[v] ?? ""),
                    body: template?.requirements.format === "NAMED" ? values.body : template?.requirements.body_variables.map((v) => values.body[v] ?? ""),
                    mediaLink: values.mediaLink,
                  }}
                />
              ) : (
                <Skeleton className="h-40" />
              )}
            </div>
            <div className="md:col-span-2">
              <DialogFooter>
                <Button type="button" variant="secondary" onClick={() => onOpenChange(false)}>
                  Cancel
                </Button>
                <Button type="submit" disabled={busy || !template || !to}>
                  {busy ? "Sending…" : "Send test"}
                </Button>
              </DialogFooter>
            </div>
          </form>
        )}
      </DialogContent>
    </Dialog>
  );
}

function Coexistence() {
  const [open, setOpen] = useState(false);
  return (
    <Panel>
      <button type="button" className="flex w-full items-center justify-between px-4 py-3 text-left" onClick={() => setOpen((o) => !o)} aria-expanded={open}>
        <span>
          <span className="block text-sm font-semibold">Using a number that is already on the WhatsApp Business app?</span>
          <span className="block text-[13px] text-muted">Eligibility check for coexistence (one number on both the app and the Cloud API)</span>
        </span>
        <i className={cn("bi text-muted", open ? "bi-chevron-up" : "bi-chevron-down")} aria-hidden />
      </button>
      {open ? (
        <div className="space-y-3 border-t border-line p-4 text-sm text-ink-soft">
          <ul className="space-y-2">
            <Check ok={null}>The WhatsApp Business app must be version 2.24.17 or newer.</Check>
            <Check ok={false}>
              Coexistence onboarding runs only through Meta&apos;s Embedded Signup, and Meta lists being a Tech Provider or Solution Partner as a requirement for the app that runs
              it. This engine connects numbers manually with a system user token instead.
            </Check>
            <Check ok={null}>Coexistence numbers are fixed at 20 messages per second (normal Cloud API numbers start at 80).</Check>
            <Check ok={null}>Numbers registered in Nigeria and South Africa are not supported.</Check>
          </ul>
          <p>
            For a private marketing engine, a separate number registered only on the Cloud API is simpler and faster. If a number you connect is shared with the Business app, it is
            detected automatically and its sending speed is capped at 20 per second.
          </p>
          <p className="text-[13px] text-muted">
            Source:{" "}
            <a className="text-accent hover:underline" href="https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/onboarding-business-app-users" target="_blank" rel="noreferrer">
              Meta, Onboard WhatsApp Business app users
            </a>
            , checked December 2026.
          </p>
        </div>
      ) : null}
    </Panel>
  );
}

function Check({ ok, children }: { ok: boolean | null; children: React.ReactNode }) {
  return (
    <li className="flex gap-2">
      <i className={cn("bi mt-0.5", ok === false ? "bi-x-circle text-danger" : ok ? "bi-check-circle text-accent" : "bi-info-circle text-info")} aria-hidden />
      <span>{children}</span>
    </li>
  );
}
