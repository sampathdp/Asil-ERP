import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { CreditNoteCreateView } from "@/components/customer-returns/credit-note-create-view";
import { ReturnCreateView } from "@/components/customer-returns/return-create-view";
import { isReturnsKind } from "@/lib/customer-returns";

export const metadata: Metadata = { title: "New customer return" };

export default async function ReturnCreatePage(props: PageProps<"/customer-returns/[kind]/create">) {
  const { kind } = await props.params;
  if (!isReturnsKind(kind)) notFound();
  return kind === "returns" ? <ReturnCreateView /> : <CreditNoteCreateView />;
}
