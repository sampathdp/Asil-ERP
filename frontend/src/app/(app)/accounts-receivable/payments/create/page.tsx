import type { Metadata } from "next";
import { ArPaymentCreateView } from "@/components/accounts-receivable/ar-payment-create-view";

export const metadata: Metadata = { title: "Record payment" };

export default function Page() {
  return <ArPaymentCreateView />;
}
