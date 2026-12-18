import type { Metadata } from "next";
import { WarehouseDetailView } from "./warehouse-detail-view";

export const metadata: Metadata = { title: "Warehouse" };

export default async function WarehousePage(props: PageProps<"/warehouses/[id]">) {
  const { id } = await props.params;
  return <WarehouseDetailView id={id} />;
}
