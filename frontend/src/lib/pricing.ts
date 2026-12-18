import type { PriceType } from "@/lib/api/types";

/** The three selling prices, in display order. */
export const priceTypes: { value: PriceType; label: string; short: string }[] = [
  { value: "wholesale_credit", label: "Wholesale credit price", short: "Wholesale credit" },
  { value: "wholesale_cash", label: "Wholesale cash price", short: "Wholesale cash" },
  { value: "retail_cash", label: "Retail cash price", short: "Retail cash" },
];
