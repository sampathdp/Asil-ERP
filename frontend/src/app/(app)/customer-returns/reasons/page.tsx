import type { Metadata } from "next";
import { ReturnReasonsView } from "@/components/customer-returns/return-reasons-view";

export const metadata: Metadata = { title: "Return reasons" };

export default function ReturnReasonsPage() {
  return <ReturnReasonsView />;
}
