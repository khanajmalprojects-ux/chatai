import ArenaBattle from "@/components/ArenaBattle";
import type { Metadata } from "next";

const slug = "code";
const title = "Code Arena — Chatai OpenSource";

export const metadata: Metadata = {
  title,
  description: "Blind head-to-head battles with  models. Vote, reveal, and climb the leaderboard.",
  alternates: { canonical: "https://chataiopensource.com/code" },
  openGraph: {
    title,
    url: "https://chataiopensource.com/code",
    type: "website",
  },
};

export default function CodeArenaPage() {
  return <ArenaBattle slug="code" />;
}
