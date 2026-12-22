import ArenaBattle from "@/components/ArenaBattle";
import type { Metadata } from "next";

export const metadata: Metadata = {
  title: "Image Edit Arena — Chatai OpenSource",
  description: "Blind head-to-head battles with image-editing models. Vote, reveal, and climb the leaderboard.",
  alternates: { canonical: "https://chataiopensource.com/image-edit" },
  openGraph: {
    title: "Image Edit Arena — Chatai OpenSource",
    url: "https://chataiopensource.com/image-edit",
    type: "website",
  },
};

export default function ImageEditArenaPage() {
  return <ArenaBattle slug="image-edit" />;
}
