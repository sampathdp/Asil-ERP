import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { PurchasingListView } from "@/components/purchasing/purchasing-list-view";
import { isKind, kinds } from "@/lib/purchasing";

export async function generateMetadata(props: PageProps<"/purchasing/[kind]">): Promise<Metadata> {
  const { kind } = await props.params;
  return { title: isKind(kind) ? kinds[kind].title : "Purchasing" };
}

export default async function PurchasingListPage(props: PageProps<"/purchasing/[kind]">) {
  const { kind } = await props.params;
  if (!isKind(kind)) notFound();
  return <PurchasingListView kind={kind} />;
}
