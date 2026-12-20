import type { Metadata } from "next";
import { PurchasingReportsView } from "@/components/purchasing/purchasing-reports-view";

export const metadata: Metadata = { title: "Purchasing reports" };

export default function PurchasingReportsPage() {
  return <PurchasingReportsView />;
}
