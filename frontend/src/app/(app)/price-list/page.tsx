import type { Metadata } from "next";
import { PriceListView } from "./price-list-view";

export const metadata: Metadata = { title: "Price list" };

export default function PriceListPage() {
  return <PriceListView />;
}
