import type { FieldValues, Path, UseFormSetError } from "react-hook-form";
import { toast } from "sonner";
import { z } from "zod";
import { isApiError } from "./api/client";

/** Mirrors the API password policy (Password::defaults in IdentityServiceProvider). */
export const passwordSchema = z
  .string()
  .min(12, "Use at least 12 characters.")
  .max(128, "Use at most 128 characters.")
  .regex(/[a-z]/, "Include a lowercase letter.")
  .regex(/[A-Z]/, "Include an uppercase letter.")
  .regex(/\d/, "Include a number.");

export const PASSWORD_HINT = "At least 12 characters with upper and lower case letters and a number.";

/** "" from an empty input becomes null for optional API fields. */
export function emptyToNull(value: string | null | undefined): string | null {
  const trimmed = value?.trim() ?? "";
  return trimmed === "" ? null : trimmed;
}

export function errorMessage(error: unknown): string {
  if (!isApiError(error)) return "Something went wrong. Please try again.";
  if (error.status >= 500 && error.correlationId) return `${error.message} (reference ${error.correlationId})`;
  return error.message;
}

/**
 * Puts API validation errors (422) on the matching form fields; anything that
 * does not belong to a field is shown as a toast. The API is the authority on
 * validation - client-side rules only give faster feedback.
 */
export function applyApiErrors<T extends FieldValues>(
  error: unknown,
  setError: UseFormSetError<T>,
  fields: readonly Path<T>[],
): void {
  if (isApiError(error) && error.status === 422) {
    let placed = false;
    for (const field of fields) {
      const message =
        error.errors[field]?.[0] ??
        Object.entries(error.errors).find(([key]) => key.startsWith(`${field}.`))?.[1]?.[0];
      if (message) {
        setError(field, { type: "server", message });
        placed = true;
      }
    }
    if (!placed) toast.error(error.message);
    return;
  }
  toast.error(errorMessage(error));
}
