import type { Metadata } from "next";
import { SupplierCreateView } from "./supplier-create-view";

export const metadata: Metadata = { title: "New supplier" };

export default function SupplierCreatePage() {
  return <SupplierCreateView />;
}
