import type { Metadata } from "next";
import { ImportProgress } from "./import-progress";

export const metadata: Metadata = { title: "Import" };

export default function ImportPage() {
  return <ImportProgress />;
}
