import type { Metadata } from "next";
import { InventoryReportsView } from "./inventory-reports-view";

export const metadata: Metadata = { title: "Inventory reports" };

export default function InventoryReportsPage() {
  return <InventoryReportsView />;
}
