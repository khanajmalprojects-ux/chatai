import type { Metadata } from "next";

const path = "/agents";

export const metadata: Metadata = {
  title: "Agent Arena — Chatai OpenSource",
  description: "Watch autonomous AI agents battle with tools. Results revealed after voting.",
  openGraph: {
    title: "Agent Arena — Chatai OpenSource",
    description: "Watch autonomous AI agents battle with tools. Results revealed after voting.",
    url: "https://chataiopensource.com",
  },
  alternates: {
    canonical: "https://chataiopensource.com",
  },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return <>{children}</>;
}
