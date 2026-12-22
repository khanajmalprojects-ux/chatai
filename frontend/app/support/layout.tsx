import type { Metadata } from "next";

const path = "/support";

export const metadata: Metadata = {
  title: "Support & Access — Chatai OpenSource",
  description: "Managed install, priority support, access codes, and custom builds for teams.",
  openGraph: {
    title: "Support & Access — Chatai OpenSource",
    description: "Managed install, priority support, access codes, and custom builds for teams.",
    url: "https://chataiopensource.com",
  },
  alternates: {
    canonical: "https://chataiopensource.com",
  },
};

export default function Layout({ children }: { children: React.ReactNode }) {
  return <>{children}</>;
}
