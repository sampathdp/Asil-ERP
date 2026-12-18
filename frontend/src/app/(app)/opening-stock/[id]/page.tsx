import type { Metadata } from "next";
import { OpeningStockBatchView } from "./opening-stock-batch-view";

export const metadata: Metadata = { title: "Opening stock batch" };

export default async function OpeningStockBatchPage(props: PageProps<"/opening-stock/[id]">) {
  const { id } = await props.params;
  return <OpeningStockBatchView id={id} />;
}
