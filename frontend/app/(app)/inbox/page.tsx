import type { Metadata } from "next";
import { PhaseNotice } from "@/components/phase-notice";

export const metadata: Metadata = { title: "Inbox" };

export default function Page() {
  return (
    <PhaseNotice
      phase={5}
      summary="Replies from your contacts."
      plans={[
        "Show incoming messages per contact",
        "Reply within the 24-hour customer service window",
        "Honour opt-out messages immediately",
      ]}
    />
  );
}
