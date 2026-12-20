import type { Metadata } from "next";
import { ShipmentsListView } from "@/components/imports/shipments-list-view";

export const metadata: Metadata = { title: "Import shipments" };

export default function ShipmentsPage() {
  return <ShipmentsListView />;
}
