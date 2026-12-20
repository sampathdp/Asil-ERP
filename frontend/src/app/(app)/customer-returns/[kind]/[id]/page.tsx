import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { ReturnDetailView } from "@/components/customer-returns/return-detail-view";
import { isReturnsKind } from "@/lib/customer-returns";

export const metadata: Metadata = { title: "Customer return" };

export default async function ReturnDetailPage(props: PageProps<"/customer-returns/[kind]/[id]">) {
  const { kind, id } = await props.params;
  if (!isReturnsKind(kind)) notFound();
  return <ReturnDetailView kind={kind} id={id} />;
}
