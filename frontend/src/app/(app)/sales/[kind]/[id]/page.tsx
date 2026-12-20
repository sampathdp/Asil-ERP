import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { SalesDetailView } from "@/components/sales/sales-detail-view";
import { isSalesKind } from "@/lib/sales";

export const metadata: Metadata = { title: "Sales document" };

export default async function SalesDetailPage(props: PageProps<"/sales/[kind]/[id]">) {
  const { kind, id } = await props.params;
  if (!isSalesKind(kind)) notFound();
  return <SalesDetailView kind={kind} id={id} />;
}
