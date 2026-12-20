import type { Metadata } from "next";
import { PurchasingDashboard } from "@/components/purchasing/purchasing-dashboard";

export const metadata: Metadata = { title: "Purchasing" };

export default function PurchasingPage() {
  return <PurchasingDashboard />;
}
