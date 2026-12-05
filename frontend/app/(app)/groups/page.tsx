import type { Metadata } from "next";
import { GroupsView } from "./view";

export const metadata: Metadata = { title: "Groups" };

export default function GroupsPage() {
  return <GroupsView />;
}
