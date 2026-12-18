import type { Metadata } from "next";
import { StockAdjustmentView } from "./stock-adjustment-view";

export const metadata: Metadata = { title: "Stock adjustment" };

export default async function StockAdjustmentPage(props: PageProps<"/stock-adjustments/[id]">) {
  const { id } = await props.params;
  return <StockAdjustmentView id={id} />;
}
