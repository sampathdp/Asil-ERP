import type { Metadata } from "next";
import { LandedCostView } from "@/components/imports/landed-cost-view";

export const metadata: Metadata = { title: "Review landed cost" };

export default async function LandedCostReviewPage(props: PageProps<"/imports/shipments/[id]/landed-cost/review">) {
  const { id } = await props.params;
  return <LandedCostView id={id} reviewMode />;
}
