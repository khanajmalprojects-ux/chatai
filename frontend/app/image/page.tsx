import ArenaBattle from "@/components/ArenaBattle";
import type { Metadata } from "next";

const slug = "image";
const title = "Image Arena — Chatai OpenSource";

export const metadata: Metadata = {
  title,
  description: "Blind head-to-head battles with  models. Vote, reveal, and climb the leaderboard.",
  alternates: { canonical: "https://chataiopensource.com/image" },
  openGraph: {
    title,
    url: "https://chataiopensource.com/image",
    type: "website",
  },
};

export default function ImageArenaPage() {
  return <ArenaBattle slug="image" />;
}
