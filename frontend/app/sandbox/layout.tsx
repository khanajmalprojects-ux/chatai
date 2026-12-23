import type { Metadata } from "next";

export const metadata: Metadata = {
  title: "Coding Sandbox — Chatai OpenSource",
  description: "Build and compare code with anonymous AI models in the Chatai OpenSource sandbox.",
  openGraph: { url: "https://chataiopensource.com/sandbox" },
  alternates: { canonical: "https://chataiopensource.com/sandbox" },
};

export default function SandboxLayout({ children }: { children: React.ReactNode }) {
  return children;
}
