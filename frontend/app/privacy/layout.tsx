import type { Metadata } from "next";


export const metadata: Metadata = {
  title: "Privacy Policy — Chatai OpenSource",
  description: "How Chatai OpenSource handles your data and privacy.",
  openGraph: {
    title: "Privacy Policy — Chatai OpenSource",
    description: "How Chatai OpenSource handles your data and privacy.",
    url: "https://chataiopensource.com/privacy",
  },
  alternates: {
    canonical: "https://chataiopensource.com/privacy",
  },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return <>{children}</>;
}
