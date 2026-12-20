import type { Metadata } from "next";
import { ImportsDashboardView } from "@/components/imports/imports-dashboard";

export const metadata: Metadata = { title: "Imports" };

export default function ImportsPage() {
  return <ImportsDashboardView />;
}
