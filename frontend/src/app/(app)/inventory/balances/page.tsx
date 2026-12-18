import type { Metadata } from "next";
import { StockBalancesView } from "./stock-balances-view";

export const metadata: Metadata = { title: "Stock on hand" };

export default async function StockBalancesPage(props: PageProps<"/inventory/balances">) {
  const { warehouse } = await props.searchParams;
  return <StockBalancesView initialWarehouseId={typeof warehouse === "string" ? warehouse : undefined} />;
}
