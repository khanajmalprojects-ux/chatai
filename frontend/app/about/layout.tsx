import type { Metadata } from "next";


export const metadata: Metadata = {
  title: "About — Chatai OpenSource",
  description: "Learn about the Chatai OpenSource project, how the arena works, and how to get support.",
  openGraph: {
    title: "About — Chatai OpenSource",
    description: "Learn about the Chatai OpenSource project, how the arena works, and how to get support.",
    url: "https://chataiopensource.com/about",
  },
  alternates: {
    canonical: "https://chataiopensource.com/about",
  },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return <>{children}</>;
}
