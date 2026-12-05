import type { Metadata } from "next";
import { SegmentEditor } from "./segment-editor";

export const metadata: Metadata = { title: "Segment" };

export default function Page() {
  return <SegmentEditor />;
}
