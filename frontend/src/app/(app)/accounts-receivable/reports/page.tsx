import type { Metadata } from "next";
import { ArReportsView } from "@/components/accounts-receivable/ar-reports-view";

export const metadata: Metadata = { title: "Receivable reports" };

export default function Page() {
  return <ArReportsView />;
}
