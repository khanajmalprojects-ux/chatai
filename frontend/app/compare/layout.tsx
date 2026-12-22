import type { Metadata } from "next";

const path = "/compare";

export const metadata: Metadata = {
  title: "Compare Models — Chatai OpenSource",
  description: "Side-by-side model comparison with live responses.",
  openGraph: {
    title: "Compare Models — Chatai OpenSource",
    description: "Side-by-side model comparison with live responses.",
    url: "https://chataiopensource.com",
  },
  alternates: {
    canonical: "https://chataiopensource.com",
  },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return <>{children}</>;
}
