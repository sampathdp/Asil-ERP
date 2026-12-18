import type { Metadata } from "next";
import { CustomerDetailView } from "./customer-detail-view";

export const metadata: Metadata = { title: "Customer" };

export default async function CustomerPage(props: PageProps<"/customers/[id]">) {
  const { id } = await props.params;
  return <CustomerDetailView id={id} />;
}
