import type { Metadata } from "next";

const path = "/models";

export const metadata: Metadata = {
  title: "Models — Chatai OpenSource",
  description: "Full model catalog with Elo ratings and vote counts.",
  openGraph: {
    title: "Models — Chatai OpenSource",
    description: "Full model catalog with Elo ratings and vote counts.",
    url: "https://chataiopensource.com",
  },
  alternates: {
    canonical: "https://chataiopensource.com",
  },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return <>{children}</>;
}
