import type { Metadata } from "next";
import { PhaseNotice } from "@/components/phase-notice";

export const metadata: Metadata = { title: "Reports" };

export default function Page() {
  return (
    <PhaseNotice
      phase={5}
      summary="Campaign results from real delivery data."
      plans={[
        "Delivery, read and failure rates per campaign",
        "Replies and opt-outs",
        "Side-by-side campaign comparison and CSV export",
      ]}
    />
  );
}
