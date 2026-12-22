import type { Metadata } from "next";

const path = "/datasets";

export const metadata: Metadata = {
  title: "Datasets — Chatai OpenSource",
  description: "Public datasets used to benchmark and evaluate AI models.",
  openGraph: {
    title: "Datasets — Chatai OpenSource",
    description: "Public datasets used to benchmark and evaluate AI models.",
    url: "https://chataiopensource.com",
  },
  alternates: {
    canonical: "https://chataiopensource.com",
  },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return <>{children}</>;
}
