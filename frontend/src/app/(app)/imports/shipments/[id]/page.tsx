import type { Metadata } from "next";
import { ShipmentDetailView } from "@/components/imports/shipment-detail-view";

export const metadata: Metadata = { title: "Import shipment" };

export default async function ShipmentDetailPage(props: PageProps<"/imports/shipments/[id]">) {
  const { id } = await props.params;
  return <ShipmentDetailView id={id} />;
}
