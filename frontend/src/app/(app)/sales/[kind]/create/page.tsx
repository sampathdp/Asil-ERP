import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { FulfilmentCreateView } from "@/components/sales/fulfilment-create-view";
import { SalesCreateView } from "@/components/sales/sales-create-view";
import { isSalesKind } from "@/lib/sales";

export const metadata: Metadata = { title: "New sales document" };

export default async function SalesCreatePage(props: PageProps<"/sales/[kind]/create">) {
  const { kind } = await props.params;
  if (!isSalesKind(kind)) notFound();
  if (kind === "quotations" || kind === "orders") return <SalesCreateView kind={kind} />;
  return <FulfilmentCreateView kind={kind} />;
}
