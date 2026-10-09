export const dynamic = 'force-dynamic';

export default async function Item({ params }) {
  const { id } = await params;
  return <h1>item:{id} (v2)</h1>;
}
