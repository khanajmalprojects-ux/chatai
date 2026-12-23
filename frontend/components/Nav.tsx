"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { useEffect, useRef, useState } from "react";

const LINKS = [
  { href: "/", label: "Battle" },
  { href: "/leaderboard", label: "Leaderboard" },
  { href: "/models", label: "Models" },
  { href: "/direct", label: "Chat" },
  { href: "/compare", label: "Compare" },
  { href: "/rewards", label: "Rewards" },
];

const ARENAS = [
  { href: "/code", label: "Code" },
  { href: "/webdev", label: "WebDev" },
  { href: "/copilot", label: "Copilot" },
  { href: "/vision", label: "Vision" },
  { href: "/search", label: "Search" },
  { href: "/image", label: "Image" },
  { href: "/video", label: "Video" },
  { href: "/audio", label: "Audio" },
  { href: "/agents", label: "Agent" },
  { href: "/document", label: "Document" },
  { href: "/image-edit", label: "Image Edit" },
];

export default function Nav() {
  const pathname = usePathname();
  const [mobileOpen, setMobileOpen] = useState(false);
  const [dropOpen, setDropOpen] = useState(false);
  const dropRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    setDropOpen(false);
    setMobileOpen(false);
  }, [pathname]);

  useEffect(() => {
    if (!dropOpen) return;
    const onDown = (e: MouseEvent) => {
      if (dropRef.current && !dropRef.current.contains(e.target as Node)) {
        setDropOpen(false);
      }
    };
    const onKey = (e: KeyboardEvent) => {
      if (e.key === "Escape") setDropOpen(false);
    };
    document.addEventListener("mousedown", onDown);
    document.addEventListener("keydown", onKey);
    return () => {
      document.removeEventListener("mousedown", onDown);
      document.removeEventListener("keydown", onKey);
    };
  }, [dropOpen]);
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
        <div ref={dropRef} className={`nav-drop${dropOpen ? " is-open" : ""}`}>
          <button
            type="button"
            className="nav-drop-toggle"
            aria-expanded={dropOpen}
            aria-haspopup="true"
            aria-current={arenaActive ? "page" : undefined}
            onClick={() => setDropOpen((v) => !v)}
            onKeyDown={(e) => {
              if (e.key === "Enter" || e.key === " ") {
                e.preventDefault();
                setDropOpen((v) => !v);
              }
            }}
          >
            Arenas
            <span className="nav-drop-arrow">▾</span>
          </button>
          <div className="nav-drop-menu" role="menu">
            {ARENAS.map((a) => (
              <Link
                key={a.href}
                href={a.href}
                role="menuitem"
                aria-current={pathname.startsWith(a.href) ? "page" : undefined}
                onClick={() => setDropOpen(false)}
              >
                {a.label}
              </Link>
            ))}
          </div>
        </div>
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
