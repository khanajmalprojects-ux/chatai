import type { Metadata } from "next";

const path = "/explorer";

export const metadata: Metadata = {
  title: "Model Explorer — Chatai OpenSource",
  description: "Browse all models by rating, license, and context window.",
  openGraph: {
    title: "Model Explorer — Chatai OpenSource",
    description: "Browse all models by rating, license, and context window.",
    url: "https://chataiopensource.com",
  },
  alternates: {
    canonical: "https://chataiopensource.com",
  },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return <>{children}</>;
}
