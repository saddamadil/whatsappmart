import type { Metadata } from "next";
import { SuppressionView } from "./view";

export const metadata: Metadata = { title: "Suppression list" };

export default function Page() {
  return <SuppressionView />;
}
