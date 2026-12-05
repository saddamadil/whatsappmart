import type { Metadata } from "next";
import { FieldsView } from "./view";

export const metadata: Metadata = { title: "Custom fields" };

export default function Page() {
  return <FieldsView />;
}
