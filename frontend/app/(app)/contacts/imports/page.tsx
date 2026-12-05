import type { Metadata } from "next";
import { ImportsList } from "./imports-list";

export const metadata: Metadata = { title: "Imports" };

export default function ImportsPage() {
  return <ImportsList />;
}
