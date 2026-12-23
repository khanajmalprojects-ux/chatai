import type { Metadata } from "next";


export const metadata: Metadata = {
  title: "Models — Chatai OpenSource",
  description: "Full model catalog with Elo ratings and vote counts.",
  openGraph: {
    title: "Models — Chatai OpenSource",
    description: "Full model catalog with Elo ratings and vote counts.",
    url: "https://chataiopensource.com/models",
  },
  alternates: {
    canonical: "https://chataiopensource.com/models",
  },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return <>{children}</>;
}
