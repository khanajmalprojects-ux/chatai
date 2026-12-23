import type { Metadata } from "next";


export const metadata: Metadata = {
  title: "Leaderboard — Chatai OpenSource",
  description: "Elo + Bradley-Terry global and per-arena rankings.",
  openGraph: {
    title: "Leaderboard — Chatai OpenSource",
    description: "Elo + Bradley-Terry global and per-arena rankings.",
    url: "https://chataiopensource.com/leaderboard",
  },
  alternates: {
    canonical: "https://chataiopensource.com/leaderboard",
  },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return <>{children}</>;
}
