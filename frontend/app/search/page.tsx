import ArenaBattle from "@/components/ArenaBattle";
import type { Metadata } from "next";

export const metadata: Metadata = {
  title: "Search Arena — Chatai OpenSource",
  description: "Blind head-to-head battles with web-grounded models. Vote, reveal, and climb the leaderboard.",
  alternates: { canonical: "https://chataiopensource.com/search" },
  openGraph: {
    title: "Search Arena — Chatai OpenSource",
    url: "https://chataiopensource.com/search",
    type: "website",
  },
};

export default function SearchArenaPage() {
  return <ArenaBattle slug="search" />;
}
