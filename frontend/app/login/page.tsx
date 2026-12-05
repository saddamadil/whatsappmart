import type { Metadata } from "next";
import { Suspense } from "react";
import { LoginForm } from "./login-form";
import { APP_NAME } from "@/lib/config";

export const metadata: Metadata = { title: "Sign in" };

export default function LoginPage() {
  return (
    <main className="flex min-h-dvh items-center justify-center px-4 py-10">
      <div className="w-full max-w-[380px]">
        <div className="mb-6 flex items-center gap-2.5">
          <span aria-hidden className="grid h-9 w-9 place-items-center rounded-lg bg-ink text-white">
            <i className="bi bi-send-check text-lg" />
          </span>
          <span className="text-base font-semibold tracking-tight">{APP_NAME}</span>
        </div>

        <div className="rounded-[var(--radius-panel)] border border-line bg-surface p-6">
          <h1 className="text-lg font-semibold">Sign in</h1>
          <p className="mt-1 text-sm text-muted">Administrator access only. Accounts are created on the server, so there is no sign-up.</p>
          <Suspense>
            <LoginForm />
          </Suspense>
        </div>

        <p className="mt-4 text-center text-[13px] text-muted">Forgot your password? Reset it on the server with <code className="rounded bg-line/60 px-1">php artisan admin:create --reset</code>.</p>
      </div>
    </main>
  );
}
