import ArenaBattle from "@/components/ArenaBattle";
import type { Metadata } from "next";

const slug = "vision";
const title = "Vision Arena — Chatai OpenSource";

export const metadata: Metadata = {
  title,
  description: "Blind head-to-head battles with  models. Vote, reveal, and climb the leaderboard.",
  alternates: { canonical: "https://chataiopensource.com/vision" },
  openGraph: {
    title,
    url: "https://chataiopensource.com/vision",
    type: "website",
  },
};

export default function VisionArenaPage() {
  return <ArenaBattle slug="vision" />;
}
