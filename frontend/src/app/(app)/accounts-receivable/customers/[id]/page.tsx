import type { Metadata } from "next";
import { ArCustomerDetailView } from "@/components/accounts-receivable/ar-customer-detail-view";

export const metadata: Metadata = { title: "Customer account" };

export default async function Page(props: PageProps<"/accounts-receivable/customers/[id]">) {
  const { id } = await props.params;
  return <ArCustomerDetailView id={id} />;
}
