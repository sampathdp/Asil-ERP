import { describe, expect, it, vi } from "vitest";
import { api, ApiError, buildQuery } from "@/lib/api/client";

function jsonResponse(status: number, body: unknown): Response {
  return new Response(body === null ? null : JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

describe("buildQuery", () => {
  it("serialises filters as filter[key] and drops empty values", () => {
    const query = buildQuery({ page: 2, search: "", sort: "-name", filter: { status: "active", role: undefined } });
    expect(query).toBe("?page=2&sort=-name&filter%5Bstatus%5D=active");
  });

  it("returns an empty string when nothing is set", () => {
    expect(buildQuery({ search: undefined })).toBe("");
  });
});

describe("api client", () => {
  it("sends cookies, a request id and no token header on GET", async () => {
    const fetchMock = vi.spyOn(globalThis, "fetch").mockResolvedValue(jsonResponse(200, { success: true, data: [] }));

    await api.get("/users", { query: { page: 1 } });

    const [url, init] = fetchMock.mock.calls[0]!;
    expect(String(url)).toBe("http://localhost:8000/api/v1/users?page=1");
    expect(init?.credentials).toBe("include");
    const headers = init?.headers as Record<string, string>;
    expect(headers["X-Request-Id"]).toBeTruthy();
    expect(headers.Authorization).toBeUndefined();
  });

  it("fetches the CSRF cookie before a mutation and echoes it back", async () => {
    const fetchMock = vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => {
      if (String(input).endsWith("/sanctum/csrf-cookie")) {
        document.cookie = "XSRF-TOKEN=abc%3D123; path=/";
        return new Response(null, { status: 204 });
      }
      return jsonResponse(200, { success: true, data: null });
    });

    await api.post("/roles", { display_name: "Stores" }, { idempotencyKey: "key-1234567890abcdef" });

    expect(String(fetchMock.mock.calls[0]![0])).toBe("http://localhost:8000/sanctum/csrf-cookie");
    const headers = fetchMock.mock.calls[1]![1]?.headers as Record<string, string>;
    expect(headers["X-XSRF-TOKEN"]).toBe("abc=123");
    expect(headers["Idempotency-Key"]).toBe("key-1234567890abcdef");
    expect(headers["Content-Type"]).toBe("application/json");
  });

  it("turns the error envelope into an ApiError", async () => {
    vi.spyOn(globalThis, "fetch").mockResolvedValue(
      jsonResponse(422, {
        success: false,
        message: "The given data was invalid.",
        code: "VALIDATION_FAILED",
        errors: { email: ["The email has already been taken."] },
        correlation_id: "req-12345678",
      }),
    );

    const error = await api.get("/users").catch((caught: unknown) => caught);

    expect(error).toBeInstanceOf(ApiError);
    const apiError = error as ApiError;
    expect(apiError.status).toBe(422);
    expect(apiError.code).toBe("VALIDATION_FAILED");
    expect(apiError.fieldError("email")).toBe("The email has already been taken.");
    expect(apiError.correlationId).toBe("req-12345678");
  });

  it("retries once with a fresh CSRF token after a 419", async () => {
    document.cookie = "XSRF-TOKEN=old; path=/";
    let mutations = 0;
    const fetchMock = vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => {
      if (String(input).endsWith("/sanctum/csrf-cookie")) {
        document.cookie = "XSRF-TOKEN=new; path=/";
        return new Response(null, { status: 204 });
      }
      mutations += 1;
      return mutations === 1
        ? jsonResponse(419, { success: false, message: "Page expired", code: "CSRF_TOKEN_MISMATCH" })
        : jsonResponse(200, { success: true, data: null });
    });

    await api.post("/auth/logout");

    expect(mutations).toBe(2);
    const lastHeaders = fetchMock.mock.calls.at(-1)![1]?.headers as Record<string, string>;
    expect(lastHeaders["X-XSRF-TOKEN"]).toBe("new");
  });

  it("reports network failures with a stable code", async () => {
    vi.spyOn(globalThis, "fetch").mockRejectedValue(new TypeError("Failed to fetch"));

    const error = (await api.get("/auth/me").catch((caught: unknown) => caught)) as ApiError;

    expect(error.code).toBe("NETWORK_ERROR");
    expect(error.status).toBe(0);
  });
});
