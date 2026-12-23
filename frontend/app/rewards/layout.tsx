import type { Metadata } from "next";

export const metadata: Metadata = {
  title: "Community Rewards — Chatai OpenSource",
  description: "Review your community contribution and rewards on Chatai OpenSource.",
  openGraph: { url: "https://chataiopensource.com/rewards" },
  alternates: { canonical: "https://chataiopensource.com/rewards" },
};

export default function RewardsLayout({ children }: { children: React.ReactNode }) {
  return children;
}
