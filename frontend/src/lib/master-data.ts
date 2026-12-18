import { z } from "zod";
import { AMOUNT_PATTERN } from "./money";

/** Mirrors the API's NIC format check (old: 9 digits + V/X; new: 12 digits). */
export const NIC_PATTERN = /^(\d{9}[VX]|\d{12})$/;

export const phoneSchema = z.string().max(30).regex(/^[0-9+\-\s()]*$/, "Use digits, spaces and + - ( ) only.");

/** Decimal string amount (never a number), as the API expects. */
export const amountSchema = z.string().trim().regex(AMOUNT_PATTERN, "Up to 4 decimal places, e.g. 1250.00.");
