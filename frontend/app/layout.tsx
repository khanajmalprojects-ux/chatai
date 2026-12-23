import type { Metadata } from "next";
import type { ReactNode } from "react";
import { headers } from "next/headers";
import { Inter, JetBrains_Mono } from "next/font/google";
import Link from "next/link";
import Nav from "@/components/Nav";
import AdManager from "@/components/AdManager";
import ConsentBanner from "@/components/ConsentBanner";
import CookieSettingsLink from "@/components/CookieSettingsLink";
import ToastProvider from "@/components/Toast";
import ThemeToggle from "@/components/ThemeToggle";
import "./globals.css";

const inter = Inter({
  variable: "--font-inter",
  subsets: ["latin"],
  weight: ["400", "500", "600", "700"],
});

const jetbrainsMono = JetBrains_Mono({
  variable: "--font-jetbrains-mono",
  subsets: ["latin"],
  weight: ["400", "500", "600", "700"],
});

// CSP nonces need request-time rendering (see proxy.ts).
export const dynamic = "force-dynamic";

export async function generateMetadata(): Promise<Metadata> {
  const requestHeaders = await headers();
  const rawPath = requestHeaders.get("x-canonical-path") ?? "/";
  const normalizedPath = rawPath.startsWith("/")
    ? rawPath.replace(/\/+$/, "") || "/"
    : "/";
  const canonical = normalizedPath === "/"
    ? "https://chataiopensource.com"
    : `https://chataiopensource.com${normalizedPath}`;
  const title = "Chatai OpenSource — AI Model Arena & Leaderboard";
  const description = "Battle AI models side-by-side, vote, and climb the Elo leaderboard.";

  return {
    metadataBase: new URL("https://chataiopensource.com"),
    title,
    description,
    openGraph: {
      title,
      description,
      url: canonical,
      type: "website",
      siteName: "Chatai OpenSource",
      images: [
        {
          url: "/og-image.png",
          width: 1200,
          height: 630,
          alt: "Chatai OpenSource — AI Model Arena",
        },
      ],
    },
    twitter: {
      card: "summary_large_image",
      title,
      description,
      images: ["/og-image.png"],
    },
    alternates: { canonical },
  };
}

const FOOTER_COLUMNS: { title: string; links: { label: string; href: string }[] }[] = [
  {
    title: "USE CASES",
    links: [
      { label: "Agent", href: "/agents" },
      { label: "WebDev", href: "/webdev" },
      { label: "Text to Image", href: "/image" },
      { label: "Compare Models", href: "/compare" },
      { label: "Sandbox", href: "/sandbox" },
    ],
  },
  {
    title: "LEADERBOARD RANKINGS",
    links: [
      { label: "Text Arena", href: "/leaderboard" },
      { label: "Code Arena", href: "/code" },
      { label: "Vision Arena", href: "/vision" },
      { label: "Models", href: "/models" },
      { label: "Explorer", href: "/explorer" },
    ],
  },
  {
    title: "COMPANY",
    links: [
      { label: "About", href: "/about" },
      { label: "Blog", href: "/blog" },
      { label: "Datasets", href: "/datasets" },
      { label: "How it Works", href: "/how-it-works" },
      { label: "FAQ", href: "/faq" },
    ],
  },
  {
    title: "LEGAL",
    links: [
      { label: "Terms of Use", href: "/terms" },
      { label: "Privacy Policy", href: "/privacy" },
      { label: "Support", href: "/support" },
    ],
  },
];

export default function RootLayout({ children }: { children: ReactNode }) {
  return (
    <html lang="en" data-theme="light" className={`${inter.variable} ${jetbrainsMono.variable}`}>
      <body>
        <div className="shell">
          <a href="#main-content" className="skip-link">Skip to content</a>
          <header className="header">
            <Link href="/" className="brand">
              Chatai<span className="brand-suffix">OpenSource</span>
            </Link>
            <Nav />
            <div className="header-actions">
              <ThemeToggle />
              <Link href="/support" className="btn-login">Log in</Link>
              <Link href="/support" className="btn-signup">Access &amp; Support</Link>
            </div>
          </header>
          <main id="main-content" className="main page">
            <ToastProvider />
            {children}
            <AdManager />
            <ConsentBanner />
          </main>

          {/* JSON-LD structured data for SEO */}
          <script
            type="application/ld+json"
            dangerouslySetInnerHTML={{
              __html: JSON.stringify({
                "@context": "https://schema.org",
                "@type": "WebSite",
                name: "Chatai OpenSource",
                url: "https://chataiopensource.com",
                description:
                  "Battle AI models side-by-side, vote, and climb the Elo leaderboard.",
                potentialAction: {
                  "@type": "SearchAction",
                  target: "https://chataiopensource.com/search?q={search_term_string}",
                  "query-input": "required name=search_term_string",
                },
              }),
            }}
          />
          <footer className="footer">
            <div className="footer-grid">
              {FOOTER_COLUMNS.map((col) => (
                <div key={col.title} className="footer-col">
                  <h4 className="footer-col-title">{col.title}</h4>
                  <ul>
                    {col.links.map((l) => (
                      <li key={l.href}>
                        <Link href={l.href}>{l.label}</Link>
                      </li>
                    ))}
                  </ul>
                </div>
              ))}
            </div>
            <div className="footer-bottom">
              <span>Chatai OpenSource © 2026</span>
              <span>Battle. Vote. Lead.</span>
              <CookieSettingsLink />
            </div>
          </footer>
        </div>
      </body>
    </html>
  );
}
