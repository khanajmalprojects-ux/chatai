import ArenaBattle from "@/components/ArenaBattle";
import type { Metadata } from "next";

const slug = "copilot";
const title = "Copilot Arena — Chatai OpenSource";

export const metadata: Metadata = {
  title,
  description: "Blind head-to-head battles with  models. Vote, reveal, and climb the leaderboard.",
  alternates: { canonical: "https://chataiopensource.com/copilot" },
  openGraph: {
    title,
    url: "https://chataiopensource.com/copilot",
    type: "website",
  },
};

export default function CopilotArenaPage() {
  return <ArenaBattle slug="copilot" />;
}
