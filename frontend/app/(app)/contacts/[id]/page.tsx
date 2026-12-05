import type { Metadata } from "next";
import { ContactDetailView } from "./contact-detail";

export const metadata: Metadata = { title: "Contact" };

export default function ContactPage() {
  return <ContactDetailView />;
}
