import type { Metadata } from "next";

export const metadata: Metadata = {
  title: "How It Works — Chatai OpenSource",
  description: "Learn how blind AI battles, community votes, and model rankings work.",
  openGraph: { url: "https://chataiopensource.com/how-it-works" },
  alternates: { canonical: "https://chataiopensource.com/how-it-works" },
};

export default function HowItWorksLayout({ children }: { children: React.ReactNode }) {
  return children;
}
