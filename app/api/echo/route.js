export const dynamic = 'force-dynamic';

export function GET(request) {
  const { searchParams } = new URL(request.url);
  return Response.json({ method: 'GET', q: searchParams.get('q'), version: 'broken-live' });
}

export async function POST(request) {
  const body = await request.json().catch(() => null);
  return Response.json({ method: 'POST', body, version: 'broken-live' });
}
