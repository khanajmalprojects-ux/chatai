import type { Metadata } from "next";

const path = "/leaderboard";

export const metadata: Metadata = {
  title: "Leaderboard — Chatai OpenSource",
  description: "Elo + Bradley-Terry global and per-arena rankings.",
  openGraph: {
    title: "Leaderboard — Chatai OpenSource",
    description: "Elo + Bradley-Terry global and per-arena rankings.",
    url: "https://chataiopensource.com",
  },
  alternates: {
    canonical: "https://chataiopensource.com",
  },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return <>{children}</>;
}
