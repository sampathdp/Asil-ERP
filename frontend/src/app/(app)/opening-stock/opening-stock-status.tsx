import { Badge } from "@/components/ui/surface";
import type { OpeningStockBatch } from "@/lib/api/types";

const labels: Record<OpeningStockBatch["status"], { label: string; tone: "warning" | "primary" | "success" | "neutral" }> = {
  draft: { label: "Draft", tone: "warning" },
  submitted: { label: "Submitted for review", tone: "primary" },
  posted: { label: "Posted", tone: "success" },
  reversed: { label: "Reversed", tone: "neutral" },
};

export function OpeningStockStatusBadge({ status }: { status: OpeningStockBatch["status"] }) {
  const { label, tone } = labels[status];
  return <Badge tone={tone}>{label}</Badge>;
}
