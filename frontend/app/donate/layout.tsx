import type { Metadata } from "next";

const path = "/donate";

export const metadata: Metadata = {
  title: "Support the Project — Chatai OpenSource",
  description: "Keep Chatai OpenSource running: donate, sponsor, or support development.",
  openGraph: {
    title: "Support the Project — Chatai OpenSource",
    description: "Keep Chatai OpenSource running: donate, sponsor, or support development.",
    url: "https://chataiopensource.com",
  },
  alternates: {
    canonical: "https://chataiopensource.com",
  },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return <>{children}</>;
}
