import type { Metadata } from "next";
import { SalesDashboard } from "@/components/sales/sales-dashboard";

export const metadata: Metadata = { title: "Sales" };

export default function SalesPage() {
  return <SalesDashboard />;
}
