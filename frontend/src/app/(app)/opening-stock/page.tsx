import type { Metadata } from "next";
import { OpeningStockView } from "./opening-stock-view";

export const metadata: Metadata = { title: "Opening stock" };

export default async function OpeningStockPage(props: PageProps<"/opening-stock">) {
  const { warehouse } = await props.searchParams;
  return <OpeningStockView initialWarehouseId={typeof warehouse === "string" ? warehouse : undefined} />;
}
