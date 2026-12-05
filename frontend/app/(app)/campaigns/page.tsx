import type { Metadata } from "next";
import { PhaseNotice } from "@/components/phase-notice";

export const metadata: Metadata = { title: "Campaigns" };

export default function Page() {
  return (
    <PhaseNotice
      phase={4}
      summary="A four-step wizard that only sends after you confirm."
      plans={[
        "Choose the audience, an approved template and its variables",
        "Preview real messages for sample recipients and catch missing variables",
        "Review totals, exclusions, account health, capacity and estimated charges before launch",
        "Pause, resume or cancel while sending; duplicate launches are blocked",
      ]}
    />
  );
}
