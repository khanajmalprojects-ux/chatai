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
  const [allowAds, setAllowAds] = useState(false);

  useEffect(() => {
    const saved = getConsent();
    setConsentState(saved);
    setAllowAds(saved === "accept");
    setReady(true);
    const onOpen = () => {
      setAllowAds(getConsent() === "accept");
      setShowManage(true);
    };
    window.addEventListener("arena:open-consent", onOpen);
    return () => window.removeEventListener("arena:open-consent", onOpen);
  }, []);

  const accept = useCallback(() => {
    setConsent("accept");
    setConsentState("accept");
    setShowManage(false);
  }, []);

  const reject = useCallback(() => {
    setConsent("decline");
    setConsentState("decline");
    setShowManage(false);
  }, []);

  const openManage = useCallback(() => {
    setAllowAds(consent === "accept");
    setShowManage(true);
  }, [consent]);

  const saveChoice = useCallback(() => {
    const next = allowAds ? "accept" : "decline";
    setConsent(next);
    setConsentState(next);
    setShowManage(false);
  }, [allowAds]);

  if (!ready) return null;
  if (consent !== null && !showManage) return null;

  if (!showManage) {
    return (
      <div className="consent-banner" role="dialog" aria-label="Advertising consent">
        <p className="consent-text">
          Ads help support this project. Choose whether to allow advertising scripts on
          reference pages. They stay off battle screens.
        </p>
        <div className="consent-actions">
          <button className="btn btn-sm btn-grad" onClick={accept}>Allow ads</button>
          <button className="btn btn-sm btn-ghost" onClick={reject}>Reject ads</button>
          <button className="btn btn-sm btn-ghost" onClick={openManage}>Settings</button>
        </div>
      </div>
    );
  }

  return (
    <div className="consent-banner consent-banner--manage" role="dialog" aria-label="Consent settings">
      <p className="consent-text">
        Choose whether advertising scripts can load on reference pages. Battle screens
        never load advertising scripts.
      </p>
      <label className="consent-option">
        <input
          type="checkbox"
          checked={allowAds}
          onChange={(event) => setAllowAds(event.target.checked)}
        />
        <span>Allow advertising scripts</span>
      </label>
      <div className="consent-actions">
        <button className="btn btn-sm btn-grad" onClick={saveChoice}>Save choice</button>
        <button className="btn btn-sm btn-ghost" onClick={reject}>Reject ads</button>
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
