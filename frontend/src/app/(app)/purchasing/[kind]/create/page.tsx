import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { PurchasingCreateView } from "@/components/purchasing/purchasing-create-view";
import { isKind } from "@/lib/purchasing";

export const metadata: Metadata = { title: "New purchasing document" };

export default async function PurchasingCreatePage(props: PageProps<"/purchasing/[kind]/create">) {
  const { kind } = await props.params;
  if (!isKind(kind)) notFound();
  return <PurchasingCreateView kind={kind} />;
}
