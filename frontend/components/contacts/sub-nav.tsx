"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { cn } from "@/lib/utils";

const TABS = [
  { href: "/contacts", label: "All contacts", exact: true },
  { href: "/contacts/imports", label: "Imports" },
  { href: "/contacts/suppression", label: "Suppression list" },
  { href: "/contacts/tags", label: "Tags" },
  { href: "/contacts/fields", label: "Custom fields" },
];

export function ContactsSubNav() {
  const pathname = usePathname();
  return (
    <nav aria-label="Contacts sections" className="-mx-4 mb-4 overflow-x-auto border-b border-line px-4 lg:-mx-6 lg:px-6">
      <ul className="flex gap-5">
        {TABS.map((t) => {
          const active = t.exact ? pathname === t.href : pathname.startsWith(t.href);
          return (
            <li key={t.href}>
              <Link
                href={t.href}
                aria-current={active ? "page" : undefined}
                className={cn(
                  "-mb-px inline-block whitespace-nowrap border-b-2 py-2.5 text-sm transition-colors",
                  active ? "border-accent font-medium text-ink" : "border-transparent text-muted hover:text-ink",
                )}
              >
                {t.label}
              </Link>
            </li>
          );
        })}
      </ul>
    </nav>
  );
}
