import { ContactsSubNav } from "@/components/contacts/sub-nav";

export default function ContactsLayout({ children }: { children: React.ReactNode }) {
  return (
    <>
      <ContactsSubNav />
      {children}
    </>
  );
}
