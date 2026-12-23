import type { Metadata } from "next";

type Props = { params: Promise<{ id: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const { id } = await params;
  const path = `/models/${encodeURIComponent(id)}`;
  const canonical = `https://chataiopensource.com${path}`;

  return {
    title: "Model Details — Chatai OpenSource",
    description: "Model capabilities, metadata, and community rating from Chatai OpenSource.",
    openGraph: { url: canonical },
    alternates: { canonical },
  };
}

export default function ModelDetailLayout({ children }: { children: React.ReactNode }) {
  return children;
}
