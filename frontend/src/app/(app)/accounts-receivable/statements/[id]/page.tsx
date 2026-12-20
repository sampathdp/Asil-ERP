import type { Metadata } from "next";
import { ArStatementView } from "@/components/accounts-receivable/ar-statement-view";

export const metadata: Metadata = { title: "Customer statement" };

export default async function Page(props: PageProps<"/accounts-receivable/statements/[id]">) {
  const { id } = await props.params;
  return <ArStatementView id={id} />;
}
