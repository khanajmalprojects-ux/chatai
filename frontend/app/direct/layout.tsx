import type { Metadata } from "next";


export const metadata: Metadata = {
  title: "Direct Chat — Chatai OpenSource",
  description: "Single-model named conversations without the arena battle format.",
  openGraph: {
    title: "Direct Chat — Chatai OpenSource",
    description: "Single-model named conversations without the arena battle format.",
    url: "https://chataiopensource.com/direct",
  },
  alternates: {
    canonical: "https://chataiopensource.com/direct",
  },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return <>{children}</>;
}
