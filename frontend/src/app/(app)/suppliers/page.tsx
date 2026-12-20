import type { Metadata } from "next";
import { SuppliersDashboard } from "./suppliers-dashboard";

export const metadata: Metadata = { title: "Suppliers" };

export default function SuppliersPage() {
  return <SuppliersDashboard />;
}
