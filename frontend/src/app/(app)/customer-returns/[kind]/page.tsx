import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { ReturnsListView } from "@/components/customer-returns/returns-list-view";
import { isReturnsKind, returnsKinds } from "@/lib/customer-returns";

export async function generateMetadata(props: PageProps<"/customer-returns/[kind]">): Promise<Metadata> {
  const { kind } = await props.params;
  return { title: isReturnsKind(kind) ? returnsKinds[kind].title : "Customer returns" };
}

export default async function ReturnsListPage(props: PageProps<"/customer-returns/[kind]">) {
  const { kind } = await props.params;
  if (!isReturnsKind(kind)) notFound();
  return <ReturnsListView kind={kind} />;
}
