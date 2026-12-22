import ArenaBattle from "@/components/ArenaBattle";
import type { Metadata } from "next";

const slug = "document";
const title = "Document Arena — Chatai OpenSource";

export const metadata: Metadata = {
  title,
  description: "Blind head-to-head battles with  models. Vote, reveal, and climb the leaderboard.",
  alternates: { canonical: "https://chataiopensource.com/document" },
  openGraph: {
    title,
    url: "https://chataiopensource.com/document",
    type: "website",
  },
};

export default function DocumentArenaPage() {
  return <ArenaBattle slug="document" />;
}
