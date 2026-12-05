import { ReportsSubNav } from "./sub-nav";

export default function Layout({ children }: { children: React.ReactNode }) {
  return (
    <>
      <ReportsSubNav />
      {children}
    </>
  );
}
