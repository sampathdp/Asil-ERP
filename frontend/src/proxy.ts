import { NextResponse, type NextRequest } from "next/server";

/**
 * Optimistic route protection only: if there is no session cookie at all, send
 * the visitor to /login before rendering anything. Whether the session is
 * actually valid is decided by the Laravel API on every request (the client
 * guard redirects on 401). This is never treated as authorisation.
 */
const SESSION_COOKIE = process.env.NEXT_PUBLIC_SESSION_COOKIE ?? "auto_diag_session";

export function proxy(request: NextRequest) {
  if (!request.cookies.has(SESSION_COOKIE)) {
    const url = request.nextUrl.clone();
    url.pathname = "/login";
    url.search = "";
    url.searchParams.set("next", request.nextUrl.pathname);
    return NextResponse.redirect(url);
  }

  return NextResponse.next();
}

export const config = {
  // Everything except auth pages, Next internals and static files.
  matcher: ["/((?!login|forgot-password|reset-password|_next/|favicon.ico|.*\\.[a-z0-9]+$).*)"],
};
