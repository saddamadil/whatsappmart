"use client";

import { SystemHealth } from "@/components/system-health";
import { Button } from "@/components/ui/button";
import { Panel, PanelHeader } from "@/components/ui/panel";
import { useLogout, useMe } from "@/hooks/use-auth";
import { formatDateTime } from "@/lib/utils";

export function SettingsView() {
  const { data: me } = useMe();
  const logout = useLogout();

  return (
    <div className="max-w-3xl space-y-5">
      <SystemHealth />

      <Panel>
        <PanelHeader title="Administrator" description="This workspace has one administrator. The account is managed on the server." />
        <dl className="divide-y divide-line text-sm">
          <Row label="Name" value={me?.name} />
          <Row label="Email" value={me?.email} />
          <Row label="Last sign-in" value={formatDateTime(me?.last_login_at)} />
        </dl>
      </Panel>

      <Panel>
        <PanelHeader title="Password" />
        <div className="space-y-2 p-4 text-sm text-ink-soft">
          <p>To change the password, run this on the server. It asks for the new password and checks its strength:</p>
          <pre className="overflow-x-auto rounded-md bg-ink px-3 py-2 text-[13px] text-white">
            docker compose exec backend php artisan admin:create --reset
          </pre>
        </div>
      </Panel>

      <Panel>
        <PanelHeader title="Session" description="Signing out ends this browser session." />
        <div className="p-4">
          <Button variant="secondary" onClick={() => logout.mutate()} disabled={logout.isPending}>
            <i className="bi bi-box-arrow-right" aria-hidden /> Sign out
          </Button>
        </div>
      </Panel>
    </div>
  );
}

function Row({ label, value }: { label: string; value?: string | null }) {
  return (
    <div className="grid grid-cols-[140px_1fr] gap-4 px-4 py-2.5">
      <dt className="text-muted">{label}</dt>
      <dd className="truncate text-ink">{value ?? "—"}</dd>
    </div>
  );
}
