import type { Metadata } from "next";
import { ArDashboardView } from "@/components/accounts-receivable/ar-dashboard";

export const metadata: Metadata = { title: "Accounts receivable" };

export default function Page() {
  return <ArDashboardView />;
}
