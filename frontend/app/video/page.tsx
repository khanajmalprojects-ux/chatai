import ArenaBattle from "@/components/ArenaBattle";
import type { Metadata } from "next";

const slug = "video";
const title = "Video Arena — Chatai OpenSource";

export const metadata: Metadata = {
  title,
  description: "Blind head-to-head battles with  models. Vote, reveal, and climb the leaderboard.",
  alternates: { canonical: "https://chataiopensource.com/video" },
  openGraph: {
    title,
    url: "https://chataiopensource.com/video",
    type: "website",
  },
};

export default function VideoArenaPage() {
  return <ArenaBattle slug="video" />;
}
