"use client";

import { useMemo } from "react";
import { Select } from "@/components/ui/field";
import { countryOptions } from "@/lib/countries";

export function CountrySelect({ id, value, onChange, emptyLabel }: { id?: string; value: string; onChange: (v: string) => void; emptyLabel?: string }) {
  const options = useMemo(() => countryOptions(), []);
  return (
    <Select id={id} value={value} onChange={(e) => onChange(e.target.value)}>
      {emptyLabel ? <option value="">{emptyLabel}</option> : null}
      {options.map((c) => (
        <option key={c.code} value={c.code}>
          {c.name} ({c.code})
        </option>
      ))}
    </Select>
  );
}
