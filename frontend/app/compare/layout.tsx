import type { Metadata } from "next";


export const metadata: Metadata = {
  title: "Compare Models — Chatai OpenSource",
  description: "Side-by-side model comparison with live responses.",
  openGraph: {
    title: "Compare Models — Chatai OpenSource",
    description: "Side-by-side model comparison with live responses.",
    url: "https://chataiopensource.com/compare",
  },
  alternates: {
    canonical: "https://chataiopensource.com/compare",
  },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return <>{children}</>;
}
