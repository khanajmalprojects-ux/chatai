import type { Metadata } from "next";

const path = "/privacy";

export const metadata: Metadata = {
  title: "Privacy Policy — Chatai OpenSource",
  description: "How Chatai OpenSource handles your data and privacy.",
  openGraph: {
    title: "Privacy Policy — Chatai OpenSource",
    description: "How Chatai OpenSource handles your data and privacy.",
    url: "https://chataiopensource.com",
  },
  alternates: {
    canonical: "https://chataiopensource.com",
  },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return <>{children}</>;
}
