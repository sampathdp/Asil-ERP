import type { Metadata } from "next";
import { StockPostingView } from "./stock-posting-view";

export const metadata: Metadata = { title: "Stock posting" };

export default async function StockPostingPage(props: PageProps<"/inventory/postings/[id]">) {
  const { id } = await props.params;
  return <StockPostingView id={id} />;
}
