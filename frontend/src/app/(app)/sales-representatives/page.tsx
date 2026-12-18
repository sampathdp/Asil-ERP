import type { Metadata } from "next";
import { SalesRepresentativesView } from "./sales-representatives-view";

export const metadata: Metadata = { title: "Sales representatives" };

export default function SalesRepresentativesPage() {
  return <SalesRepresentativesView />;
}
