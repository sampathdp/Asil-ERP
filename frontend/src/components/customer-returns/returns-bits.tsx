"use client";

import { Badge } from "@/components/ui/surface";
import { returnsStatusTone } from "@/lib/customer-returns";
import { humanize } from "@/lib/purchasing";

export function ReturnsStatusBadge({ status, label }: { status: string; label?: string }) {
  return <Badge tone={returnsStatusTone(status)}>{label ?? humanize(status)}</Badge>;
}
