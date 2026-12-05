import { NextResponse, type NextRequest } from "next/server";

/**
 * Optimistic check only: send visitors without a session cookie to /login before rendering.
 * The real authorization happens in Laravel on every API call (401 -> client redirects to /login).
 */
const SESSION_COOKIE = process.env.SESSION_COOKIE_NAME || "wme_session";

export function proxy(request: NextRequest) {
  if (!request.cookies.has(SESSION_COOKIE)) {
    const url = new URL("/login", request.url);
    if (request.nextUrl.pathname !== "/") url.searchParams.set("next", request.nextUrl.pathname);
    return NextResponse.redirect(url);
  }
  return NextResponse.next();
}

export const config = {
  matcher: ["/", "/dashboard/:path*", "/contacts/:path*", "/groups/:path*", "/segments/:path*", "/campaigns/:path*", "/templates/:path*", "/inbox/:path*", "/reports/:path*", "/whatsapp/:path*", "/settings/:path*"],
};
