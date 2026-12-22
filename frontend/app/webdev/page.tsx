import ArenaBattle from "@/components/ArenaBattle";
import type { Metadata } from "next";

const slug = "webdev";
const title = "Webdev Arena — Chatai OpenSource";

export const metadata: Metadata = {
  title,
  description: "Blind head-to-head battles with  models. Vote, reveal, and climb the leaderboard.",
  alternates: { canonical: "https://chataiopensource.com/webdev" },
  openGraph: {
    title,
    url: "https://chataiopensource.com/webdev",
    type: "website",
  },
};

export default function WebdevArenaPage() {
  return <ArenaBattle slug="webdev" />;
}
