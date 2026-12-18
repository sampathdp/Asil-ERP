import type { Metadata } from "next";
import { SalesRepresentativeDetailView } from "./sales-representative-detail-view";

export const metadata: Metadata = { title: "Sales representative" };

export default async function SalesRepresentativePage(props: PageProps<"/sales-representatives/[id]">) {
  const { id } = await props.params;
  return <SalesRepresentativeDetailView id={id} />;
}
