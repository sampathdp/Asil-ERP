import type { Metadata } from "next";
import { ShipmentCostCreateView } from "@/components/imports/shipment-costs";

export const metadata: Metadata = { title: "Add import charge" };

export default async function ShipmentCostCreatePage(props: PageProps<"/imports/shipments/[id]/costs/create">) {
  const { id } = await props.params;
  return <ShipmentCostCreateView id={id} />;
}
