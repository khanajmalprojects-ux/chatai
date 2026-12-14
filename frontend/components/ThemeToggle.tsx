"use client";

import { useEffect, useState } from "react";

const KEY = "arena-theme";

function applyTheme(theme: string) {
  document.documentElement.dataset.theme = theme;
}

export default function ThemeToggle() {
  const [dark, setDark] = useState(false);

  useEffect(() => {
    // Prefer system setting if no explicit preference stored
    const stored = localStorage.getItem(KEY);
    let initial: boolean;
    if (stored === "dark" || stored === "light") {
      initial = stored === "dark";
    } else {
      const system = window.matchMedia("(prefers-color-scheme: dark)");
      initial = system.matches;
      system.addEventListener("change", (e) => {
        const next = e.matches;
        setDark(next);
        applyTheme(next ? "dark" : "light");
      });
    }
    setDark(initial);
    applyTheme(initial ? "dark" : "light");

    const el = document.documentElement;
    const observer = new MutationObserver(() => {
      setDark(el.dataset.theme === "dark");
    });
    observer.observe(el, { attributes: true, attributeFilter: ["data-theme"] });
    return () => observer.disconnect();
  }, []);

  const toggle = () => {
    const next = !dark;
    setDark(next);
    applyTheme(next ? "dark" : "light");
    localStorage.setItem(KEY, next ? "dark" : "light");
  };

  return (
    <button
      className="icon-btn"
      onClick={toggle}
      aria-label={dark ? "Switch to light mode" : "Switch to dark mode"}
      title={dark ? "Light mode" : "Dark mode"}
    >
      {dark ? "☀" : "☾"}
    </button>
  );
}
