export const dynamicParams = false;

export function generateStaticParams() {
  return [{ slug: 'hello' }, { slug: 'world' }];
}

export default async function Post({ params }) {
  const { slug } = await params;
  return <h1>export-post:{slug}</h1>;
}
