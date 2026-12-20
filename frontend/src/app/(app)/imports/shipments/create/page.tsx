import type { Metadata } from "next";
import { ShipmentCreateView } from "@/components/imports/shipment-form";

export const metadata: Metadata = { title: "New import shipment" };

export default function ShipmentCreatePage() {
  return <ShipmentCreateView />;
}
