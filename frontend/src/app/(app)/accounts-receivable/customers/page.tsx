import type { Metadata } from "next";
import { ArCustomersView } from "@/components/accounts-receivable/ar-customers-view";

export const metadata: Metadata = { title: "Customer accounts" };

export default function Page() {
  return <ArCustomersView />;
}
