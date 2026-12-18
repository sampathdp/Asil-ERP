import { Badge } from "@/components/ui/surface";
import type { MovementType, StockAdjustmentStatus, StockTransferStatus } from "@/lib/api/types";
import {
  adjustmentStatusLabels,
  adjustmentStatusTones,
  movementTypeLabels,
  transferStatusLabels,
  transferStatusTones,
} from "@/lib/inventory";
import { formatQuantity } from "@/lib/money";
import { cn } from "@/lib/utils";

export function AdjustmentStatusBadge({ status }: { status: StockAdjustmentStatus }) {
  return <Badge tone={adjustmentStatusTones[status]}>{adjustmentStatusLabels[status]}</Badge>;
}

export function TransferStatusBadge({ status }: { status: StockTransferStatus }) {
  return <Badge tone={transferStatusTones[status]}>{transferStatusLabels[status]}</Badge>;
}

export function MovementTypeBadge({ type, label }: { type: MovementType; label?: string }) {
  const inbound = ["opening_stock", "adjustment_in", "transfer_in", "reversal_in", "purchase_receipt", "customer_return"].includes(type);
  return <Badge tone={type === "transfer_loss" ? "danger" : inbound ? "success" : "warning"}>{label ?? movementTypeLabels[type] ?? type}</Badge>;
}

/** "+12 PCS" / "-2.5 L" with in/out colouring. */
export function SignedQuantity({ quantityIn, quantityOut, unit }: { quantityIn: string; quantityOut: string; unit?: string }) {
  const inbound = !/^0+(\.0+)?$/.test(quantityIn);
  const value = inbound ? quantityIn : quantityOut;
  return (
    <span className={cn("tabular-nums whitespace-nowrap", inbound ? "text-success" : "text-danger")}>
      {inbound ? "+" : "−"}
      {formatQuantity(value)}
      {unit ? ` ${unit}` : ""}
    </span>
  );
}
