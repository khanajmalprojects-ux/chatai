"use client";

import { usePathname } from "next/navigation";
import { useEffect, useState } from "react";

const ZONE_1 = process.env.NEXT_PUBLIC_AD_ZONE ?? "11916272"; // 5gvci, reference pages only
// The second ad tag that loaded on every page was removed in Phase 0: a
// third-party script in <head> can hook fetch/XHR and read model response
// text, breaking blind Battle integrity. Do not re-add an every-page tag.

const KEY = "arena-consent";

const REFERENCE_ROUTES = new Set([
  "/blog",
  "/faq",
  "/about",
  "/terms",
  "/privacy",
  "/how-it-works",
  "/datasets",
  "/support",
  "/search",
]);

type Consent = "accept" | "decline" | null;

function injectAdScripts(includeTag1: boolean) {
  const head = document.head;
  if (!head) return;

  if (includeTag1 && ZONE_1 && ZONE_1 !== "0") {
    const s = document.createElement("script");
    s.src = `https://5gvci.com/act/files/tag.min.js?z=${ZONE_1}`;
    s.setAttribute("data-cfasync", "false");
    s.async = true;
    head.appendChild(s);
  }
}

export default function AdManager() {
  const pathname = usePathname();
  const [consent, setConsent] = useState<Consent>(null);
  const [ready, setReady] = useState(false);

  useEffect(() => {
    let stored: Consent = null;
    try {
      const v = localStorage.getItem(KEY);
      if (v === "accept" || v === "decline") stored = v;
    } catch {
      /* private mode */
    }
    setConsent(stored);
    setReady(true);
  }, []);

  useEffect(() => {
    if (consent === "accept") {
      const includeTag1 = REFERENCE_ROUTES.has(pathname ?? "");
      injectAdScripts(includeTag1);
    }
  }, [consent, pathname]);

  if (!ready || consent !== null) return null;

  const accept = () => {
    try {
      localStorage.setItem(KEY, "accept");
    } catch {
      /* ignore */
    }
    setConsent("accept");
  };

  const decline = () => {
    try {
      localStorage.setItem(KEY, "decline");
    } catch {
      /* ignore */
    }
    setConsent("decline");
  };

  return (
    <div className="consent-banner" role="dialog" aria-label="Advertising consent">
      <p className="consent-text">
        This site shows ads to keep it free. Allow third-party ads?
      </p>
      <div className="consent-actions">
        <button className="btn btn-sm btn-grad" onClick={accept}>Allow</button>
        <button className="btn btn-sm btn-ghost" onClick={decline}>No thanks</button>
      </div>
    </div>
  );
}
