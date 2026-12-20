import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { SalesListView } from "@/components/sales/sales-list-view";
import { isSalesKind, salesKinds } from "@/lib/sales";

export async function generateMetadata(props: PageProps<"/sales/[kind]">): Promise<Metadata> {
  const { kind } = await props.params;
  return { title: isSalesKind(kind) ? salesKinds[kind].title : "Sales" };
}

export default async function SalesListPage(props: PageProps<"/sales/[kind]">) {
  const { kind } = await props.params;
  if (!isSalesKind(kind)) notFound();
  return <SalesListView kind={kind} />;
}
