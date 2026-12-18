import type { Metadata } from "next";
import { StockTransfersView } from "./stock-transfers-view";

export const metadata: Metadata = { title: "Warehouse transfers" };

export default function StockTransfersPage() {
  return <StockTransfersView />;
}
