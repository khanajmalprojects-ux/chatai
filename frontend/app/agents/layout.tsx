import type { Metadata } from "next";


export const metadata: Metadata = {
  title: "Agent Arena — Chatai OpenSource",
  description: "Watch autonomous AI agents battle with tools. Results revealed after voting.",
  openGraph: {
    title: "Agent Arena — Chatai OpenSource",
    description: "Watch autonomous AI agents battle with tools. Results revealed after voting.",
    url: "https://chataiopensource.com/agents",
  },
  alternates: {
    canonical: "https://chataiopensource.com/agents",
  },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return <>{children}</>;
}
