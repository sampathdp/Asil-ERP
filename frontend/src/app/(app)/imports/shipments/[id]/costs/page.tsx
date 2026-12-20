import type { Metadata } from "next";
import { ShipmentCostsView } from "@/components/imports/shipment-costs";

export const metadata: Metadata = { title: "Import charges" };

export default async function ShipmentCostsPage(props: PageProps<"/imports/shipments/[id]/costs">) {
  const { id } = await props.params;
  return <ShipmentCostsView id={id} />;
}
