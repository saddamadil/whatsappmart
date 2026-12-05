"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useQueryClient } from "@tanstack/react-query";
import { useRouter, useSearchParams } from "next/navigation";
import { useState } from "react";
import { useForm } from "react-hook-form";
import { z } from "zod";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { ME_KEY } from "@/hooks/use-auth";
import { ApiError } from "@/lib/api";
import { authService } from "@/services/auth";

const schema = z.object({
  email: z.email("Enter a valid email address."),
  password: z.string().min(1, "Enter your password."),
  remember: z.boolean(),
});

type Values = z.infer<typeof schema>;

function safeNext(next: string | null): string {
  // Only same-site relative paths: never redirect to another origin.
  return next && next.startsWith("/") && !next.startsWith("//") ? next : "/dashboard";
}

export function LoginForm() {
  const router = useRouter();
  const params = useSearchParams();
  const qc = useQueryClient();
  const [formError, setFormError] = useState<string | null>(null);
  const [showPassword, setShowPassword] = useState(false);

  const {
    register,
    handleSubmit,
    setError,
    formState: { errors, isSubmitting },
  } = useForm<Values>({ resolver: zodResolver(schema), defaultValues: { email: "", password: "", remember: false } });

  const onSubmit = async (values: Values) => {
    setFormError(null);
    try {
      const admin = await authService.login(values);
      qc.setQueryData(ME_KEY, admin);
      router.replace(safeNext(params.get("next")));
    } catch (e) {
      if (e instanceof ApiError && e.status === 422 && e.errors.email) {
        setFormError(e.errors.email[0]);
      } else if (e instanceof ApiError && e.status === 422) {
        for (const [field, msgs] of Object.entries(e.errors)) setError(field as keyof Values, { message: msgs[0] });
      } else {
        setFormError(e instanceof Error ? e.message : "Sign-in failed. Try again.");
      }
    }
  };

  return (
    <form onSubmit={handleSubmit(onSubmit)} noValidate className="mt-5 space-y-4">
      {formError ? (
        <div role="alert" className="flex gap-2 rounded-md bg-danger-soft px-3 py-2 text-[13px] text-danger">
          <i className="bi bi-exclamation-circle mt-px" aria-hidden />
          <span>{formError}</span>
        </div>
      ) : null}

      <div className="space-y-1.5">
        <Label htmlFor="email">Email</Label>
        <Input id="email" type="email" autoComplete="username" autoFocus aria-invalid={!!errors.email} {...register("email")} />
        {errors.email ? <p className="text-[13px] text-danger">{errors.email.message}</p> : null}
      </div>

      <div className="space-y-1.5">
        <Label htmlFor="password">Password</Label>
        <div className="relative">
          <Input
            id="password"
            type={showPassword ? "text" : "password"}
            autoComplete="current-password"
            className="pr-10"
            aria-invalid={!!errors.password}
            {...register("password")}
          />
          <button
            type="button"
            onClick={() => setShowPassword((v) => !v)}
            className="absolute inset-y-0 right-0 grid w-10 place-items-center text-muted hover:text-ink"
            aria-label={showPassword ? "Hide password" : "Show password"}
          >
            <i className={`bi ${showPassword ? "bi-eye-slash" : "bi-eye"}`} aria-hidden />
          </button>
        </div>
        {errors.password ? <p className="text-[13px] text-danger">{errors.password.message}</p> : null}
      </div>

      <label className="flex items-center gap-2 text-[13px] text-ink-soft">
        <input type="checkbox" className="h-4 w-4 accent-[var(--accent)]" {...register("remember")} />
        Keep me signed in on this device
      </label>

      <Button type="submit" size="lg" className="w-full" disabled={isSubmitting}>
        {isSubmitting ? "Signing in…" : "Sign in"}
      </Button>
    </form>
  );
}
