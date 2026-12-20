import type { Metadata } from "next";
import { ImportsReportsView } from "@/components/imports/imports-reports-view";

export const metadata: Metadata = { title: "Import reports" };

export default function ImportsReportsPage() {
  return <ImportsReportsView />;
}
