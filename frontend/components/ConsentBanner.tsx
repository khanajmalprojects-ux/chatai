"use client";

import { useState, useEffect, useCallback } from "react";
import { useRouter } from "next/navigation";

const KEY = "arena-consent";
type ConsentState = "accept" | "decline" | null;

export function getConsent(): ConsentState {
  if (typeof window === "undefined") return null;
  try {
    const v = localStorage.getItem(KEY);
    return v === "accept" || v === "decline" ? v : null;
  } catch {
    return null;
  }
}

export function setConsent(v: ConsentState) {
  if (typeof window === "undefined") return;
  try {
    if (v === null) localStorage.removeItem(KEY);
    else localStorage.setItem(KEY, v);
  } catch {
    /* private mode */
  }
  window.dispatchEvent(new CustomEvent("arena:consent", { detail: v }));
}

export default function ConsentBanner() {
  const router = useRouter();
  const [consent, setConsentState] = useState<ConsentState>(null);
  const [ready, setReady] = useState(false);
  const [showManage, setShowManage] = useState(false);

  useEffect(() => {
    setConsentState(getConsent());
    setReady(true);
    const onOpen = () => setShowManage(true);
    window.addEventListener("arena:open-consent", onOpen);
    return () => window.removeEventListener("arena:open-consent", onOpen);
  }, []);

  const accept = useCallback(() => {
    setConsent("accept");
    setConsentState("accept");
  }, []);

  const reject = useCallback(() => {
    setConsent("decline");
    setConsentState("decline");
  }, []);

  const openManage = useCallback(() => {
    setShowManage(true);
  }, []);

  if (!ready) return null;
  if (consent !== null && !showManage) return null;

  if (!showManage) {
    return (
      <div className="consent-banner" role="dialog" aria-label="Advertising consent">
        <p className="consent-text">
          This site uses ads to stay free. We also use a few analytics cookies to understand
          how the arena is used. You can change this at any time.
        </p>
        <div className="consent-actions">
          <button className="btn btn-sm btn-grad" onClick={accept}>Accept all</button>
          <button className="btn btn-sm btn-ghost" onClick={reject}>Reject all</button>
          <button className="btn btn-sm btn-ghost" onClick={openManage}>Manage</button>
        </div>
      </div>
    );
  }

  return (
    <div className="consent-banner consent-banner--manage" role="dialog" aria-label="Consent settings">
      <p className="consent-text">
        Choose which categories you allow. &quot;Reject all&quot; disables ads and analytics.
        &quot;Accept all&quot; enables both.
      </p>
      <div className="consent-actions">
        <button className="btn btn-sm btn-grad" onClick={accept}>Accept all</button>
        <button className="btn btn-sm btn-ghost" onClick={reject}>Reject all</button>
        <button
          className="btn btn-sm btn-ghost"
          onClick={() => {
            setShowManage(false);
            router.refresh();
          }}
        >
          Close
        </button>
      </div>
    </div>
  );
}
