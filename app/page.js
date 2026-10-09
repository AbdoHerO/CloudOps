import Missing from './does-not-exist';
import Image from 'next/image';
import { headers } from 'next/headers';

export const dynamic = 'force-dynamic';

export default async function Home() {
  const h = await headers();
  return (
    <main>
      <h1>CloudOps Next.js test broken</h1>
      <p id="rendered">rendered-on-server:{new Date().toISOString()}</p>
      <p id="pid">pid:{process.pid}</p>
      <p id="message">message:{process.env.CLOUDOPS_TEST_MESSAGE ?? 'unset'}</p>
      <p id="public">public:{process.env.NEXT_PUBLIC_BUILD_LABEL ?? 'unset'}</p>
      <p id="proxy">proxy-seen:{h.get('x-cloudops-proxy-seen') ?? 'no'}</p>
      <Image src="/logo.png" alt="CloudOps test logo" width={64} height={64} priority />
      <Missing />
    </main>
  );
}
