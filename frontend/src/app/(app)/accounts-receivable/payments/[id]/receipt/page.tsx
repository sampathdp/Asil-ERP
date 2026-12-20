import type { Metadata } from "next";
import { ArReceiptView } from "@/components/accounts-receivable/ar-receipt-view";

export const metadata: Metadata = { title: "Receipt" };

export default async function Page(props: PageProps<"/accounts-receivable/payments/[id]/receipt">) {
  const { id } = await props.params;
  return <ArReceiptView id={id} />;
}
