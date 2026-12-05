"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { cn } from "@/lib/utils";
import { APP_NAME } from "@/lib/config";
import { NAV } from "./nav";

export function Sidebar({ onNavigate }: { onNavigate?: () => void }) {
  const pathname = usePathname();

  return (
    <nav aria-label="Main" className="flex h-full flex-col">
      <div className="flex h-14 items-center gap-2.5 border-b border-line px-4">
        <span aria-hidden className="grid h-7 w-7 place-items-center rounded-md bg-ink text-white">
          <i className="bi bi-send-check text-[15px]" />
        </span>
        <span className="truncate text-[15px] font-semibold tracking-tight text-ink">{APP_NAME}</span>
      </div>

      <div className="flex-1 overflow-y-auto px-2 py-3">
        {NAV.map((group) => (
          <div key={group.label} className="mb-4 last:mb-0">
            <p className="px-2 pb-1 text-2xs font-medium text-muted">{group.label}</p>
            <ul className="space-y-px">
              {group.items.map((item) => {
                const active = pathname === item.href || pathname.startsWith(`${item.href}/`);
                return (
                  <li key={item.href}>
                    <Link
                      href={item.href}
                      onClick={onNavigate}
                      aria-current={active ? "page" : undefined}
                      className={cn(
                        "group flex h-8 items-center gap-2.5 rounded-md px-2 text-sm transition-colors",
                        active ? "bg-accent-soft font-medium text-accent" : "text-ink-soft hover:bg-canvas hover:text-ink",
                      )}
                    >
                      <i className={cn("bi text-[15px]", item.icon, active ? "text-accent" : "text-muted group-hover:text-ink-soft")} aria-hidden />
                      <span className="flex-1 truncate">{item.label}</span>
                      {item.phase ? (
                        <span className="rounded bg-canvas px-1.5 text-2xs text-muted ring-1 ring-line" title={`Arrives in build phase ${item.phase}`}>
                          Soon
                        </span>
                      ) : null}
                    </Link>
                  </li>
                );
              })}
            </ul>
          </div>
        ))}
      </div>

      <p className="border-t border-line px-4 py-3 text-2xs leading-relaxed text-muted">
        Private workspace. Campaigns only send after you approve them.
      </p>
    </nav>
  );
}
