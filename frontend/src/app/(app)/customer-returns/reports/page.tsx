import type { Metadata } from "next";
import { ReturnsReportsView } from "@/components/customer-returns/returns-reports-view";

export const metadata: Metadata = { title: "Return reports" };

export default function ReturnReportsPage() {
  return <ReturnsReportsView />;
}
