import { NextResponse } from 'next/server';

// Next.js middleware (called "proxy" since Next.js 16): runs before every matched request.
export function proxy(request) {
  if (request.nextUrl.pathname === '/old-page') {
    return NextResponse.redirect(new URL('/', request.url), 308);
  }
  const headers = new Headers(request.headers);
  headers.set('x-cloudops-proxy-seen', 'broken-live');
  const response = NextResponse.next({ request: { headers } });
  response.headers.set('x-cloudops-proxy', 'broken-live');
  return response;
}

export const config = {
  matcher: ['/((?!_next/static|_next/image|favicon.ico|logo.png).*)'],
};
