import type { Metadata } from "next";

const path = "/about";

export const metadata: Metadata = {
  title: "About — Chatai OpenSource",
  description: "Learn about the Chatai OpenSource project, how the arena works, and how to get support.",
  openGraph: {
    title: "About — Chatai OpenSource",
    description: "Learn about the Chatai OpenSource project, how the arena works, and how to get support.",
    url: "https://chataiopensource.com",
  },
  alternates: {
    canonical: "https://chataiopensource.com",
  },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return <>{children}</>;
}
