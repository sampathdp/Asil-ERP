import type { Metadata } from "next";
import { ArPaymentsView } from "@/components/accounts-receivable/ar-payments-view";

export const metadata: Metadata = { title: "Cheques" };

export default function Page() {
  return <ArPaymentsView kind="cheques" />;
}
