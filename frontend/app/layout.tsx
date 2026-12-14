import type { Metadata } from "next";
import type { ReactNode } from "react";
import { Inter, JetBrains_Mono } from "next/font/google";
import Link from "next/link";
import Nav from "@/components/Nav";
import AdManager from "@/components/AdManager";
import ToastProvider from "@/components/Toast";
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

export const metadata: Metadata = {
  title: "Chatai OpenSource — Model Arena",
  description:
    "Battle AI models side-by-side, vote, and climb the Elo leaderboard.",
};

export default function RootLayout({ children }: { children: ReactNode }) {
  return (
    <html lang="en" data-theme="light" className={`${inter.variable} ${jetbrainsMono.variable}`}>
      <body>
        <div className="shell">
          <div className="bg-mesh" aria-hidden="true" />
          <header className="header">
            <Link href="/" className="brand">
              <span className="brand-mark">A</span>
              Chatai OpenSource
            </Link>
            <Nav />
          </header>
          <main className="main page">
            <ToastProvider />
            {children}
            <AdManager />
          </main>
          <footer className="footer">
            Chatai OpenSource · self-hosted model arena
          </footer>
        </div>
      </body>
    </html>
  );
}
