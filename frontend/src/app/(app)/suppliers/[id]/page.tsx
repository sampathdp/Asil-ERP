import type { Metadata } from "next";
import { SupplierDetailView } from "./supplier-detail-view";

export const metadata: Metadata = { title: "Supplier" };

export default async function SupplierPage(props: PageProps<"/suppliers/[id]">) {
  const { id } = await props.params;
  return <SupplierDetailView id={id} />;
}
