import type { Metadata } from "next";
import { WhatsAppView } from "./whatsapp-view";

export const metadata: Metadata = { title: "WhatsApp connection" };

export default function WhatsAppPage() {
  return <WhatsAppView />;
}
