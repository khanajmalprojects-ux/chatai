"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { useState } from "react";
import ThemeToggle from "./ThemeToggle";

const LINKS = [
  { href: "/", label: "Battle", icon: "swords" },
  { href: "/leaderboard", label: "Leaderboard", icon: "trophy" },
  { href: "/models", label: "Models", icon: "cube" },
  { href: "/direct", label: "Chat", icon: "message" },
  { href: "/compare", label: "Compare", icon: "columns" },
];

const ARENAS = [
  { href: "/code", label: "Code", icon: "code" },
  { href: "/webdev", label: "WebDev", icon: "browser" },
  { href: "/copilot", label: "Copilot", icon: "sparkles" },
  { href: "/vision", label: "Vision", icon: "image" },
  { href: "/search", label: "Search", icon: "search" },
  { href: "/document", label: "Document", icon: "file-text" },
  { href: "/image", label: "Text-to-Image", icon: "image" },
  { href: "/image-edit", label: "Image Edit", icon: "edit" },
  { href: "/video", label: "Text-to-Video", icon: "video" },
  { href: "/audio", label: "Audio", icon: "volume-2" },
];

export default function Nav() {
  const pathname = usePathname();
  const [mobileOpen, setMobileOpen] = useState(false);
  const isActive = (href: string) =>
    href === "/" ? pathname === "/" : pathname.startsWith(href);

  const arenaActive = ARENAS.some((a) => pathname.startsWith(a.href));

  return (
    <>
      <nav className="nav" aria-label="Primary">
        {LINKS.map((l) => (
          <Link
            key={l.href}
            href={l.href}
            aria-current={isActive(l.href) ? "page" : undefined}
          >
            {l.label}
          </Link>
        ))}
        <div className="nav-drop">
          <button
            type="button"
            className="nav-drop-toggle"
            aria-expanded="false"
            aria-haspopup="true"
            aria-current={arenaActive ? "page" : undefined}
          >
            Arenas
          </button>
          <div className="nav-drop-menu" role="menu">
            {ARENAS.map((a) => (
              <Link
                key={a.href}
                href={a.href}
                role="menuitem"
                aria-current={pathname.startsWith(a.href) ? "page" : undefined}
              >
                {a.label}
              </Link>
            ))}
          </div>
        </div>
        <ThemeToggle />
      </nav>
      <button
        type="button"
        className="mobile-nav-toggle"
        aria-expanded={mobileOpen}
        aria-label={mobileOpen ? "Close menu" : "Open menu"}
        onClick={() => setMobileOpen((v) => !v)}
      >
        {mobileOpen ? "✕" : "☰"}
      </button>
      {mobileOpen && (
        <div className="mobile-nav-menu" role="menu">
          {[...LINKS, ...ARENAS].map((l) => (
            <Link
              key={l.href}
              href={l.href}
              role="menuitem"
              aria-current={isActive(l.href) ? "page" : undefined}
              onClick={() => setMobileOpen(false)}
            >
              {l.label}
            </Link>
          ))}
        </div>
      )}
    </>
  );
}
