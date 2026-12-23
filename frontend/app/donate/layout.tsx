import type { Metadata } from "next";


export const metadata: Metadata = {
  title: "Support the Project — Chatai OpenSource",
  description: "Keep Chatai OpenSource running: donate, sponsor, or support development.",
  openGraph: {
    title: "Support the Project — Chatai OpenSource",
    description: "Keep Chatai OpenSource running: donate, sponsor, or support development.",
    url: "https://chataiopensource.com/donate",
  },
  alternates: {
    canonical: "https://chataiopensource.com/donate",
  },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return <>{children}</>;
}
