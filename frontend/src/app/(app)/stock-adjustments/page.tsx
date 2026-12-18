import type { Metadata } from "next";
import { StockAdjustmentsView } from "./stock-adjustments-view";

export const metadata: Metadata = { title: "Stock adjustments" };

export default function StockAdjustmentsPage() {
  return <StockAdjustmentsView />;
}
