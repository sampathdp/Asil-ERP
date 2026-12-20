import type { Metadata } from "next";
import { SupplierEditView } from "./supplier-edit-view";

export const metadata: Metadata = { title: "Edit supplier" };

export default async function SupplierEditPage(props: PageProps<"/suppliers/[id]/edit">) {
  const { id } = await props.params;
  return <SupplierEditView id={id} />;
}
