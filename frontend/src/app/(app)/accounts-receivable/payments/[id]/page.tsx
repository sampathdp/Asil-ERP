import type { Metadata } from "next";
import { ArPaymentDetailView } from "@/components/accounts-receivable/ar-payment-detail-view";

export const metadata: Metadata = { title: "Payment" };

export default async function Page(props: PageProps<"/accounts-receivable/payments/[id]">) {
  const { id } = await props.params;
  return <ArPaymentDetailView id={id} />;
}
