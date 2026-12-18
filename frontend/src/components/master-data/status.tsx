import { Badge } from "@/components/ui/surface";
import type { ApprovalStatus } from "@/lib/api/types";

const approvalTones: Record<ApprovalStatus, "warning" | "success" | "neutral" | "danger"> = {
  pending_approval: "warning",
  active: "success",
  inactive: "neutral",
  rejected: "danger",
};

const approvalLabels: Record<ApprovalStatus, string> = {
  pending_approval: "Pending approval",
  active: "Active",
  inactive: "Inactive",
  rejected: "Rejected",
};

export const approvalStatusOptions = (Object.keys(approvalLabels) as ApprovalStatus[]).map((value) => ({
  value,
  label: approvalLabels[value],
}));

export function ApprovalStatusBadge({ status }: { status: ApprovalStatus }) {
  return <Badge tone={approvalTones[status]}>{approvalLabels[status]}</Badge>;
}

export function ActiveBadge({ active }: { active: boolean }) {
  return <Badge tone={active ? "success" : "neutral"}>{active ? "Active" : "Inactive"}</Badge>;
}

export type ApprovalAction = "approve" | "reject" | "resubmit" | "deactivate" | "activate";

/**
 * Workflow actions available from a status, filtered by what the user may do.
 * Mirrors ApprovalStatus on the API (which enforces it again).
 */
export function approvalActions(
  status: ApprovalStatus,
  allowed: { approve: boolean; resubmit: boolean; changeStatus: boolean },
): ApprovalAction[] {
  switch (status) {
    case "pending_approval":
      return allowed.approve ? ["approve", "reject"] : [];
    case "rejected":
      return allowed.resubmit ? ["resubmit"] : [];
    case "active":
      return allowed.changeStatus ? ["deactivate"] : [];
    case "inactive":
      return allowed.changeStatus ? ["activate"] : [];
  }
}

/** Actions that must be justified with a reason. */
export const reasonRequired: Record<ApprovalAction, boolean> = {
  approve: false,
  reject: true,
  resubmit: false,
  deactivate: true,
  activate: false,
};

export const actionLabels: Record<ApprovalAction, string> = {
  approve: "Approve",
  reject: "Reject",
  resubmit: "Resubmit for approval",
  deactivate: "Deactivate",
  activate: "Activate",
};
