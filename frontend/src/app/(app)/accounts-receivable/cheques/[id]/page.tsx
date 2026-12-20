import type { Metadata } from "next";
import { ArChequeDetailView } from "@/components/accounts-receivable/ar-cheque-detail-view";

export const metadata: Metadata = { title: "Cheque" };

export default async function Page(props: PageProps<"/accounts-receivable/cheques/[id]">) {
  const { id } = await props.params;
  return <ArChequeDetailView id={id} />;
}
