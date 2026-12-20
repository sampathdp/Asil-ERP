import type { Metadata } from "next";
import { ReturnsDashboard } from "@/components/customer-returns/returns-dashboard";

export const metadata: Metadata = { title: "Customer returns" };

export default function CustomerReturnsPage() {
  return <ReturnsDashboard />;
}
