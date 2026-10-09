import Link from 'next/link';

export default function Home() {
  return (
    <main>
      <h1>export-home</h1>
      <p id="label">label:{process.env.NEXT_PUBLIC_BUILD_LABEL ?? 'unset'}</p>
      <Link href="/about">About</Link> <Link href="/blog/hello">Hello</Link>
    </main>
  );
}
