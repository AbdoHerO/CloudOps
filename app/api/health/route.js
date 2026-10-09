export const dynamic = 'force-dynamic';

export function GET() {
  return Response.json(
    { ok: false, version: 'broken-live', pid: process.pid, node: process.version, uptime: Math.round(process.uptime()) },
    { status: 503 },
  );
}
