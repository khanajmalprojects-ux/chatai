import type { Metadata } from "next";

const path = "/terms";

export const metadata: Metadata = {
  title: "Terms of Service — Chatai OpenSource",
  description: "Terms of use for Chatai OpenSource.",
  openGraph: {
    title: "Terms of Service — Chatai OpenSource",
    description: "Terms of use for Chatai OpenSource.",
    url: "https://chataiopensource.com",
  },
  alternates: {
    canonical: "https://chataiopensource.com",
  },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return <>{children}</>;
}
