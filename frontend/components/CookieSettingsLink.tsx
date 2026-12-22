"use client";

import { useEffect, useState } from "react";

export default function CookieSettingsLink() {
  const [mounted, setMounted] = useState(false);

  useEffect(() => {
    setMounted(true);
  }, []);

  if (!mounted) return <span className="cookie-settings-link">Cookie settings</span>;

  return (
    <button
      type="button"
      className="cookie-settings-link"
      style={{ background: "none", border: 0, padding: 0, font: "inherit", color: "inherit", cursor: "pointer" }}
      onClick={() => {
        window.dispatchEvent(new CustomEvent("arena:open-consent"));
      }}
    >
      Cookie settings
    </button>
  );
}
