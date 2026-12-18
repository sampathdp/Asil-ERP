import type { Metadata } from "next";
import { StockLedgerView } from "./stock-ledger-view";

export const metadata: Metadata = { title: "Stock ledger" };

export default async function StockLedgerPage(props: PageProps<"/inventory/ledger">) {
  const { product, warehouse, reference } = await props.searchParams;
  const pick = (value: string | string[] | undefined) => (typeof value === "string" ? value : undefined);
  return <StockLedgerView initialFilter={{ product_id: pick(product), warehouse_id: pick(warehouse), reference: pick(reference) }} />;
}
