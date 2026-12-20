import type { Metadata } from "next";
import { ExchangeRatesView } from "@/components/imports/exchange-rates-view";

export const metadata: Metadata = { title: "Exchange rates" };

export default function ExchangeRatesPage() {
  return <ExchangeRatesView />;
}
