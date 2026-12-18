/**
 * HTTP client for the Laravel API (Sanctum SPA cookie authentication).
 *
 * - Sends cookies (credentials: "include"); no token is ever stored in
 *   localStorage/sessionStorage.
 * - Before the first state-changing request it fetches /sanctum/csrf-cookie and
 *   echoes the XSRF-TOKEN cookie back in the X-XSRF-TOKEN header.
 * - Every request carries an X-Request-Id so frontend actions can be traced in
 *   backend logs and audit records.
 * - Errors are normalised into ApiError with the backend's code/errors.
 */
import type { ApiErrorBody } from "./types";

export const API_URL = (process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000").replace(/\/$/, "");
const API_PREFIX = "/api/v1";

export class ApiError extends Error {
  readonly status: number;
  readonly code: string;
  readonly errors: Record<string, string[]>;
  readonly correlationId: string | null;

  constructor(status: number, body: Partial<ApiErrorBody> | null, fallbackMessage: string) {
    super(body?.message ?? fallbackMessage);
    this.name = "ApiError";
    this.status = status;
    this.code = body?.code ?? `HTTP_${status}`;
    this.errors = body?.errors ?? {};
    this.correlationId = body?.correlation_id ?? null;
  }

  /** First validation message for a field, if any. */
  fieldError(field: string): string | undefined {
    return this.errors[field]?.[0];
  }
}

export function isApiError(error: unknown): error is ApiError {
  return error instanceof ApiError;
}

type Method = "GET" | "POST" | "PUT" | "PATCH" | "DELETE";
type QueryValue = string | number | boolean | null | undefined;

export interface RequestOptions {
  query?: Record<string, QueryValue | Record<string, QueryValue>>;
  body?: unknown;
  /** Makes a create request safe to retry (double clicks, flaky networks). */
  idempotencyKey?: string;
  signal?: AbortSignal;
}

export function readCookie(name: string): string | null {
  if (typeof document === "undefined") return null;
  const match = document.cookie.split("; ").find((row) => row.startsWith(`${name}=`));
  return match ? decodeURIComponent(match.slice(name.length + 1)) : null;
}

function requestId(): string {
  return typeof crypto !== "undefined" && "randomUUID" in crypto
    ? crypto.randomUUID()
    : `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`;
}

export function newIdempotencyKey(): string {
  return requestId();
}

/** Serialises { search: "x", filter: { status: "active" } } as search=x&filter[status]=active. */
export function buildQuery(query: RequestOptions["query"]): string {
  if (!query) return "";
  const params = new URLSearchParams();
  for (const [key, value] of Object.entries(query)) {
    if (value === null || value === undefined || value === "") continue;
    if (typeof value === "object") {
      for (const [inner, innerValue] of Object.entries(value)) {
        if (innerValue === null || innerValue === undefined || innerValue === "") continue;
        params.append(`${key}[${inner}]`, String(innerValue));
      }
    } else {
      params.append(key, String(value));
    }
  }
  const text = params.toString();
  return text ? `?${text}` : "";
}

let csrfRequest: Promise<void> | null = null;

export async function ensureCsrfCookie(force = false): Promise<void> {
  if (!force && readCookie("XSRF-TOKEN")) return;
  csrfRequest ??= fetch(`${API_URL}/sanctum/csrf-cookie`, {
    credentials: "include",
    headers: { Accept: "application/json" },
  })
    .then(() => undefined)
    .finally(() => {
      csrfRequest = null;
    });
  return csrfRequest;
}

async function send(method: Method, path: string, options: RequestOptions, isRetry: boolean): Promise<Response> {
  const mutating = method !== "GET";
  if (mutating) await ensureCsrfCookie();

  const headers: Record<string, string> = {
    Accept: "application/json",
    "X-Requested-With": "XMLHttpRequest",
    "X-Request-Id": requestId(),
  };
  const xsrf = readCookie("XSRF-TOKEN");
  if (xsrf) headers["X-XSRF-TOKEN"] = xsrf;
  if (options.idempotencyKey) headers["Idempotency-Key"] = options.idempotencyKey;

  let body: BodyInit | undefined;
  if (options.body instanceof FormData) {
    body = options.body;
  } else if (options.body !== undefined) {
    headers["Content-Type"] = "application/json";
    body = JSON.stringify(options.body);
  }

  const response = await fetch(`${API_URL}${API_PREFIX}${path}${buildQuery(options.query)}`, {
    method,
    headers,
    body,
    credentials: "include",
    signal: options.signal,
  });

  // 419 = CSRF token expired: refresh it once and retry.
  if (response.status === 419 && mutating && !isRetry) {
    await ensureCsrfCookie(true);
    return send(method, path, options, true);
  }

  return response;
}

export async function apiRequest<T>(method: Method, path: string, options: RequestOptions = {}): Promise<T> {
  let response: Response;
  try {
    response = await send(method, path, options, false);
  } catch (error) {
    if (error instanceof DOMException && error.name === "AbortError") throw error;
    throw new ApiError(0, { code: "NETWORK_ERROR" }, "Cannot reach the server. Check your connection and try again.");
  }

  const text = await response.text();
  let json: unknown = null;
  if (text) {
    try {
      json = JSON.parse(text);
    } catch {
      json = null;
    }
  }

  if (!response.ok) {
    throw new ApiError(response.status, json as Partial<ApiErrorBody> | null, `Request failed (${response.status}).`);
  }

  return json as T;
}

export const api = {
  get: <T>(path: string, options?: RequestOptions) => apiRequest<T>("GET", path, options),
  post: <T>(path: string, body?: unknown, options?: RequestOptions) => apiRequest<T>("POST", path, { ...options, body }),
  put: <T>(path: string, body?: unknown, options?: RequestOptions) => apiRequest<T>("PUT", path, { ...options, body }),
  delete: <T>(path: string, options?: RequestOptions) => apiRequest<T>("DELETE", path, options),
};
