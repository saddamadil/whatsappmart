import type { Metadata } from "next";
import { MessagesView } from "./messages-view";

export const metadata: Metadata = { title: "Message history" };

export default function Page() {
  return <MessagesView />;
}
