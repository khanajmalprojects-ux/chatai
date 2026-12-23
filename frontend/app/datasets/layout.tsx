import type { Metadata } from "next";


export const metadata: Metadata = {
  title: "Datasets — Chatai OpenSource",
  description: "Public datasets used to benchmark and evaluate AI models.",
  openGraph: {
    title: "Datasets — Chatai OpenSource",
    description: "Public datasets used to benchmark and evaluate AI models.",
    url: "https://chataiopensource.com/datasets",
  },
  alternates: {
    canonical: "https://chataiopensource.com/datasets",
  },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return <>{children}</>;
}
