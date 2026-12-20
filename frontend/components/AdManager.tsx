"use client";

import { usePathname } from "next/navigation";
import { useEffect, useState } from "react";
import { getConsent } from "@/components/ConsentBanner";

const ZONE_1 = process.env.NEXT_PUBLIC_AD_ZONE ?? "11916272";
// The second ad tag that loaded on every page was removed in Phase 0: a
// third-party script in <head> can hook fetch/XHR and read model response
// text, breaking blind Battle integrity. Do not re-add an every-page tag.

const REFERENCE_ROUTES = new Set([
  "/blog",
  "/faq",
  "/about",
  "/terms",
  "/privacy",
  "/how-it-works",
  "/datasets",
  "/support",
  "/donate",
  "/search",
]);

function injectAdScripts(includeTag1: boolean) {
  const head = document.head;
  if (!head) return;
  if (includeTag1 && ZONE_1 && ZONE_1 !== "0") {
    // Remove any previously-injected ad script before re-injecting,
    // so a consent change (accept → decline) actually removes the tag.
    const existing = head.querySelector(`script[src*="5gvci.com"]`);
    if (existing) existing.remove();

    const s = document.createElement("script");
    s.src = `https://5gvci.com/act/files/tag.min.js?z=${ZONE_1}`;
    s.setAttribute("data-cfasync", "false");
    s.async = true;
    head.appendChild(s);
  }
}

export default function AdManager() {
  const pathname = usePathname();
  const [consent, setConsentState] = useState<null | "accept" | "decline">(null);
  const [ready, setReady] = useState(false);

  useEffect(() => {
    setConsentState(getConsent());
    setReady(true);
  }, []);

  // Ad scripts are injected only when consent === "accept" AND we are on a
  // reference route. Before the user has consented, nothing is injected.
  useEffect(() => {
    if (consent === "accept") {
      const includeTag1 = REFERENCE_ROUTES.has(pathname ?? "");
      injectAdScripts(includeTag1);
    } else {
      // Declined or no consent: make sure no ad script is in the DOM.
      injectAdScripts(false);
    }
  }, [consent, pathname]);

  if (!ready || consent !== null) return null;

  return null;
}
