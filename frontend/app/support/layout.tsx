import type { Metadata } from "next";


export const metadata: Metadata = {
  title: "Support & Access — Chatai OpenSource",
  description: "Managed install, priority support, access codes, and custom builds for teams.",
  openGraph: {
    title: "Support & Access — Chatai OpenSource",
    description: "Managed install, priority support, access codes, and custom builds for teams.",
    url: "https://chataiopensource.com/support",
  },
  alternates: {
    canonical: "https://chataiopensource.com/support",
  },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return <>{children}</>;
}
