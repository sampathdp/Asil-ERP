import type { Metadata } from "next";
import { LandedCostsListView } from "@/components/imports/landed-cost-view";

export const metadata: Metadata = { title: "Landed costs" };

export default function LandedCostsPage() {
  return <LandedCostsListView />;
}
