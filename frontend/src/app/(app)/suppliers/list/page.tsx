import type { Metadata } from "next";
import { SuppliersListView } from "./suppliers-list-view";

export const metadata: Metadata = { title: "Supplier list" };

export default function SupplierListPage() {
  return <SuppliersListView />;
}
