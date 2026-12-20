import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { PurchasingDetailView } from "@/components/purchasing/purchasing-detail-view";
import { isKind } from "@/lib/purchasing";

export const metadata: Metadata = { title: "Purchasing document" };

export default async function PurchasingDetailPage(props: PageProps<"/purchasing/[kind]/[id]">) {
  const { kind, id } = await props.params;
  if (!isKind(kind)) notFound();
  return <PurchasingDetailView kind={kind} id={id} />;
}
