import type { Metadata } from "next";
import { SupplierAccountScreen } from "./supplier-account-screen";

export const metadata: Metadata = { title: "Supplier account" };

export default async function SupplierAccountPage(props: PageProps<"/suppliers/[id]/account">) {
  const { id } = await props.params;
  return <SupplierAccountScreen id={id} />;
}
