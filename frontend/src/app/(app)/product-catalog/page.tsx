import type { Metadata } from "next";
import { ProductCatalogView } from "./product-catalog-view";

export const metadata: Metadata = { title: "Categories & units" };

export default function ProductCatalogPage() {
  return <ProductCatalogView />;
}
