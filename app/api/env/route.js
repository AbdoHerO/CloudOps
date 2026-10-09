import { createHash } from 'node:crypto';

export const dynamic = 'force-dynamic';

export function GET() {
  const secret = process.env.CLOUDOPS_TEST_SECRET;
  return Response.json({
    message: process.env.CLOUDOPS_TEST_MESSAGE ?? null,
    has_secret: Boolean(secret),
    secret_sha256: secret ? createHash('sha256').update(secret).digest('hex') : null,
  });
}
