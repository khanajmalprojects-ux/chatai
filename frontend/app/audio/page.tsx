import ArenaBattle from "@/components/ArenaBattle";
import type { Metadata } from "next";

const slug = "audio";
const title = "Audio Arena — Chatai OpenSource";

export const metadata: Metadata = {
  title,
  description: "Blind head-to-head battles with  models. Vote, reveal, and climb the leaderboard.",
  alternates: { canonical: "https://chataiopensource.com/audio" },
  openGraph: {
    title,
    url: "https://chataiopensource.com/audio",
    type: "website",
  },
};

export default function AudioArenaPage() {
  return <ArenaBattle slug="audio" />;
}
