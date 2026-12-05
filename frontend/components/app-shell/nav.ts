export interface NavItem {
  href: string;
  label: string;
  icon: string;
  phase?: number;
}

export interface NavGroup {
  label: string;
  items: NavItem[];
}

/** Grouped by the job the administrator is doing. `phase` marks screens that arrive in a later build phase. */
export const NAV: NavGroup[] = [
  { label: "Overview", items: [{ href: "/dashboard", label: "Dashboard", icon: "bi-grid-1x2" }] },
  {
    label: "Audience",
    items: [
      { href: "/contacts", label: "Contacts", icon: "bi-person-lines-fill" },
      { href: "/groups", label: "Groups", icon: "bi-collection" },
      { href: "/segments", label: "Segments", icon: "bi-funnel", phase: 4 },
    ],
  },
  {
    label: "Messaging",
    items: [
      { href: "/campaigns", label: "Campaigns", icon: "bi-send", phase: 4 },
      { href: "/templates", label: "Templates", icon: "bi-file-earmark-text" },
      { href: "/inbox", label: "Inbox", icon: "bi-chat-left-text", phase: 5 },
    ],
  },
  { label: "Results", items: [{ href: "/reports", label: "Reports", icon: "bi-bar-chart-line", phase: 5 }] },
  {
    label: "Setup",
    items: [
      { href: "/whatsapp", label: "WhatsApp connection", icon: "bi-whatsapp" },
      { href: "/settings", label: "Settings", icon: "bi-gear" },
    ],
  },
];

export const ALL_ITEMS = NAV.flatMap((g) => g.items);
