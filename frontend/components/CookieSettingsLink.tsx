"use client";

import { useEffect, useState } from "react";

export default function CookieSettingsLink() {
  const [mounted, setMounted] = useState(false);

  useEffect(() => {
    setMounted(true);
  }, []);

  if (!mounted) return <span className="cookie-settings-link">Cookie settings</span>;

  return (
    <a
      className="cookie-settings-link"
      href="javascript:void(0)"
      onClick={() => {
        try {
          localStorage.removeItem("arena-consent");
        } catch {
          /* ignore */
        }
        window.location.reload();
      }}
    >
      Cookie settings
    </a>
  );
}
