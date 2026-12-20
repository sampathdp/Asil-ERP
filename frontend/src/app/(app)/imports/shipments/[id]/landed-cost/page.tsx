import type { Metadata } from "next";
import { LandedCostView } from "@/components/imports/landed-cost-view";

export const metadata: Metadata = { title: "Landed cost" };

export default async function LandedCostPage(props: PageProps<"/imports/shipments/[id]/landed-cost">) {
  const { id } = await props.params;
  return <LandedCostView id={id} />;
}
