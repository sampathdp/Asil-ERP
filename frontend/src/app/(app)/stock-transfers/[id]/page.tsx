import type { Metadata } from "next";
import { StockTransferView } from "./stock-transfer-view";

export const metadata: Metadata = { title: "Warehouse transfer" };

export default async function StockTransferPage(props: PageProps<"/stock-transfers/[id]">) {
  const { id } = await props.params;
  return <StockTransferView id={id} />;
}
