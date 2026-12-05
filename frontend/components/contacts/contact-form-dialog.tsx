"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useState } from "react";
import { Controller, useForm } from "react-hook-form";
import { toast } from "sonner";
import { z } from "zod";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogFooter } from "@/components/ui/dialog";
import { Field } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { applyApiErrors } from "@/lib/errors";
import { contactsService } from "@/services/contacts";
import type { ContactDetail } from "@/types/contacts";
import { CountrySelect } from "./country-select";

const schema = z.object({
  phone: z.string().trim().min(5, "Enter a phone number."),
  region: z.string().length(2),
  name: z.string().trim().max(255),
  email: z.union([z.literal(""), z.email("Enter a valid email address.")]),
  company: z.string().trim().max(255),
  city: z.string().trim().max(120),
});
type Values = z.infer<typeof schema>;

const DEFAULT_REGION = process.env.NEXT_PUBLIC_DEFAULT_REGION || "US";

export function ContactFormDialog({ open, onOpenChange, onCreated }: { open: boolean; onOpenChange: (o: boolean) => void; onCreated: (c: ContactDetail) => void }) {
  const [busy, setBusy] = useState(false);
  const {
    register,
    control,
    handleSubmit,
    setError,
    reset,
    formState: { errors },
  } = useForm<Values>({ resolver: zodResolver(schema), defaultValues: { phone: "", region: DEFAULT_REGION, name: "", email: "", company: "", city: "" } });

  const submit = handleSubmit(async (v) => {
    setBusy(true);
    try {
      const c = await contactsService.create({ ...v, email: v.email || null });
      toast.success(`Added ${c.name ?? c.phone}. Record their consent before including them in campaigns.`);
      reset();
      onOpenChange(false);
      onCreated(c);
    } catch (e) {
      const msg = applyApiErrors(e, setError as never);
      if (!Object.keys((e as { errors?: object }).errors ?? {}).length) toast.error(msg);
    } finally {
      setBusy(false);
    }
  });

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent title="Add contact" description="The number is checked and stored in international format. New contacts start without consent.">
        <form onSubmit={submit} noValidate className="space-y-3">
          <div className="grid gap-3 sm:grid-cols-[1fr_1.2fr]">
            <Field id="region" label="Number's country" hint="Used when the number has no +country code">
              <Controller control={control} name="region" render={({ field }) => <CountrySelect id="region" value={field.value} onChange={field.onChange} />} />
            </Field>
            <Field id="phone" label="WhatsApp number" error={errors.phone?.message}>
              <Input id="phone" inputMode="tel" autoComplete="off" placeholder="+1 415 555 2671" aria-invalid={!!errors.phone} {...register("phone")} />
            </Field>
          </div>
          <Field id="name" label="Name" error={errors.name?.message}>
            <Input id="name" {...register("name")} />
          </Field>
          <Field id="email" label="Email" error={errors.email?.message}>
            <Input id="email" type="email" aria-invalid={!!errors.email} {...register("email")} />
          </Field>
          <div className="grid gap-3 sm:grid-cols-2">
            <Field id="company" label="Company">
              <Input id="company" {...register("company")} />
            </Field>
            <Field id="city" label="City">
              <Input id="city" {...register("city")} />
            </Field>
          </div>
          <DialogFooter>
            <Button type="button" variant="secondary" onClick={() => onOpenChange(false)}>
              Cancel
            </Button>
            <Button type="submit" disabled={busy}>
              {busy ? "Adding…" : "Add contact"}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
