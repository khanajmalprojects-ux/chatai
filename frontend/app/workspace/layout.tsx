import type { Metadata } from "next";

const path = "/workspace";

export const metadata: Metadata = {
  title: "Workspace — Chatai OpenSource",
  description: "Persistent multi-model chat threads with CRUD and titles.",
  openGraph: {
    title: "Workspace — Chatai OpenSource",
    description: "Persistent multi-model chat threads with CRUD and titles.",
    url: "https://chataiopensource.com",
  },
  alternates: {
    canonical: "https://chataiopensource.com",
  },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return <>{children}</>;
}
