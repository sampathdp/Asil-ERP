import type { Metadata } from "next";
import { SalesReportsView } from "@/components/sales/sales-reports-view";

export const metadata: Metadata = { title: "Sales reports" };

export default function SalesReportsPage() {
  return <SalesReportsView />;
}
