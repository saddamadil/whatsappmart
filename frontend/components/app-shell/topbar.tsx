"use client";

import { usePathname } from "next/navigation";
import { useLogout, useMe } from "@/hooks/use-auth";
import { Button } from "@/components/ui/button";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import { APP_NAME } from "@/lib/config";
import { ALL_ITEMS } from "./nav";

export function Topbar({ onOpenNav }: { onOpenNav: () => void }) {
  const pathname = usePathname();
  const { data: me } = useMe();
  const logout = useLogout();
  const current = ALL_ITEMS.find((i) => pathname === i.href || pathname.startsWith(`${i.href}/`));
  const initials = (me?.name ?? "")
    .split(" ")
    .map((p) => p[0])
    .join("")
    .slice(0, 2)
    .toUpperCase();

  return (
    <header className="sticky top-0 z-30 flex h-14 items-center gap-3 border-b border-line bg-surface/95 px-4 backdrop-blur supports-[backdrop-filter]:bg-surface/80 lg:px-6">
      <Button variant="ghost" size="icon" className="lg:hidden" onClick={onOpenNav} aria-label="Open navigation">
        <i className="bi bi-list text-lg" />
      </Button>
      <h1 className="flex-1 truncate text-base font-semibold text-ink">{current?.label ?? APP_NAME}</h1>

      <DropdownMenu>
        <DropdownMenuTrigger asChild>
          <button
            type="button"
            className="flex items-center gap-2 rounded-md py-1 pl-1 pr-2 text-sm text-ink-soft hover:bg-canvas"
            aria-label="Account menu"
          >
            <span className="grid h-7 w-7 place-items-center rounded-full bg-ink text-2xs font-semibold text-white">{initials || "A"}</span>
            <span className="hidden max-w-40 truncate sm:inline">{me?.name}</span>
            <i className="bi bi-chevron-down text-xs text-muted" aria-hidden />
          </button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end">
          <DropdownMenuLabel>
            <span className="block font-medium text-ink">{me?.name}</span>
            <span className="block truncate">{me?.email}</span>
          </DropdownMenuLabel>
          <DropdownMenuSeparator />
          <DropdownMenuItem onSelect={() => logout.mutate()}>
            <i className="bi bi-box-arrow-right" aria-hidden /> Sign out
          </DropdownMenuItem>
        </DropdownMenuContent>
      </DropdownMenu>
    </header>
  );
}
