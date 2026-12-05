import type { Metadata } from "next";
import { PhaseNotice } from "@/components/phase-notice";

export const metadata: Metadata = { title: "Segments" };

export default function Page() {
  return (
    <PhaseNotice
      phase={4}
      summary="Rule-based audiences that update as your contacts change."
      plans={[
        "Combine AND/OR rules on country, state, city, industry, company, source, group, tags, status, consent, custom fields, last interaction and product interest",
        "Preview the matching contacts and the total before saving",
        "Always exclude suppressed and invalid numbers; no rule can bypass consent",
      ]}
    />
  );
}
