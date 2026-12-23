import type { Metadata } from "next";

export const metadata: Metadata = {
  title: "Shared Battle — Chatai OpenSource",
  description: "A shared, read-only comparison from Chatai OpenSource.",
  robots: { index: false, follow: false },
  alternates: { canonical: "https://chataiopensource.com/battle" },
};

export default function BattleLayout({ children }: { children: React.ReactNode }) {
  return children;
}
