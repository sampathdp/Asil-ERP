import type { Metadata } from "next";
import { ShipmentEditView } from "@/components/imports/shipment-form";

export const metadata: Metadata = { title: "Edit import shipment" };

export default async function ShipmentEditPage(props: PageProps<"/imports/shipments/[id]/edit">) {
  const { id } = await props.params;
  return <ShipmentEditView id={id} />;
}
