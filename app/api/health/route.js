export const dynamic = 'force-dynamic';

// Healthy on the process's own port, failing behind Nginx (which adds X-Real-IP): the release
// passes the check before the switch and fails the one after it, so it is rolled back.
export function GET(request) {
  const ok = request.headers.get('x-real-ip') === null;
  return Response.json({ ok, version: 'broken-live', pid: process.pid }, { status: ok ? 200 : 503 });
}
