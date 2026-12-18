import { toast } from "sonner";
import { isApiError } from "@/lib/api/client";
import { errorMessage } from "@/lib/forms";
import { lineProblems } from "@/lib/inventory";

/** Shows why a posting was refused, with the line-level problems (e.g. insufficient stock on line 2). */
export function toastPostingError(error: unknown): void {
  const details = isApiError(error) ? lineProblems(error.errors) : [];
  toast.error(errorMessage(error), details.length > 0 ? { description: details.join("\n") } : undefined);
}
