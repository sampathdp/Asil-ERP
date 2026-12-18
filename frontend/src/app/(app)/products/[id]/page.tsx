import type { Metadata } from "next";
import { ProductDetailView } from "./product-detail-view";

export const metadata: Metadata = { title: "Product" };

export default async function ProductPage(props: PageProps<"/products/[id]">) {
  const { id } = await props.params;
  return <ProductDetailView id={id} />;
}
