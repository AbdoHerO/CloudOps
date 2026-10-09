export const dynamic = 'force-dynamic';

export function GET() {
  return Response.json(
    { ok: true, version: 'crash', pid: process.pid, node: process.version, uptime: Math.round(process.uptime()) },
    { status: 200 },
  );
}
