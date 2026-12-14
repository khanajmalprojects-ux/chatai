"use client";

import { useState } from "react";
import Link from "next/link";
import ContentPage from "@/components/ContentPage";

async function postJson(path: string, body: unknown) {
  const res = await fetch(path, {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify(body),
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok || !data.ok) {
    throw new Error(data.error || data.message || "Request failed.");
  }
  return data;
}

export default function SupportPage() {
  const [authMode, setAuthMode] = useState<"login" | "register">("login");
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [authMsg, setAuthMsg] = useState<string | null>(null);
  const [authErr, setAuthErr] = useState<string | null>(null);
  const [code, setCode] = useState("");
  const [redeemMsg, setRedeemMsg] = useState<string | null>(null);
  const [redeemErr, setRedeemErr] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const submitAuth = async (e: React.FormEvent) => {
    e.preventDefault();
    setAuthErr(null);
    setAuthMsg(null);
    setBusy(true);
    try {
      const r = await postJson("/api/auth.php", { action: authMode, email, password });
      setAuthMsg(r.message || "Done.");
      setPassword("");
    } catch (err) {
      setAuthErr(err instanceof Error ? err.message : "Request failed.");
    } finally {
      setBusy(false);
    }
  };

  const submitRedeem = async (e: React.FormEvent) => {
    e.preventDefault();
    setRedeemErr(null);
    setRedeemMsg(null);
    if (!code.trim()) {
      setRedeemErr("Enter your code.");
      return;
    }
    setBusy(true);
    try {
      const r = await postJson("/api/redeem.php", { code: code.trim() });
      setRedeemMsg(r.message || "Unlimited chats unlocked!");
      setCode("");
    } catch (err) {
      setRedeemErr(err instanceof Error ? err.message : "Request failed.");
    } finally {
      setBusy(false);
    }
  };

  return (
    <ContentPage
      eyebrow="Support"
      title="Support chataiopensource"
      lede="The arena is free to use and open source. If it is useful to you, the most direct help is a one-time gift or paying for a managed setup — both go straight back into keeping the project running."
    >
      <section className="content-section">
        <h2>Sign in</h2>
        <p>Create a free account to carry your unlimited access across devices.</p>
        <form className="content-actions" onSubmit={submitAuth} style={{ flexDirection: "column", alignItems: "stretch" }}>
          <div style={{ display: "grid", gap: 10 }}>
            <input
              type="email"
              className="select"
              placeholder="Email"
              autoComplete="email"
              required
              value={email}
              onChange={(e) => setEmail(e.target.value)}
            />
            <input
              type="password"
              className="select"
              placeholder="Password (8+ characters)"
              autoComplete="current-password"
              minLength={8}
              required
              value={password}
              onChange={(e) => setPassword(e.target.value)}
            />
          </div>
          <div className="content-actions">
            <button className="btn btn-grad" type="submit" onClick={() => setAuthMode("login")} disabled={busy}>
              Sign in
            </button>
            <button className="btn btn-ghost" type="submit" onClick={() => setAuthMode("register")} disabled={busy}>
              Create account
            </button>
          </div>
        </form>
        {authMsg && <p className="doc-note" style={{ color: "var(--ok)" }}>{authMsg}</p>}
        {authErr && <p className="error-banner" style={{ marginTop: 10 }}>{authErr}</p>}
      </section>

      <section className="content-section">
        <h2>Unlock unlimited chats</h2>
        <p>Free users get a limited number of chats per device. Redeem an access code to unlock unlimited chat.</p>
        <form className="content-actions" onSubmit={submitRedeem}>
          <input
            type="text"
            className="select"
            placeholder="Enter your access code"
            autoComplete="off"
            style={{ flex: 1, minWidth: 200 }}
            value={code}
            onChange={(e) => setCode(e.target.value)}
            disabled={busy}
          />
          <button className="btn btn-grad" type="submit" disabled={busy}>Redeem</button>
        </form>
        {redeemMsg && <p className="doc-note" style={{ color: "var(--ok)" }}>{redeemMsg}</p>}
        {redeemErr && <p className="error-banner" style={{ marginTop: 10 }}>{redeemErr}</p>}
      </section>

      <section className="content-section">
        <h2>Give a one-time gift</h2>
        <p>No accounts, no subscription — just a thank-you that helps cover hosting, model costs and time. Any amount is appreciated.</p>
        <div className="content-actions">
          <a className="btn btn-grad btn-glow" href="mailto:support@chataiopensource.com?subject=Donation">Donate</a>
        </div>
      </section>

      <section className="content-section">
        <h2>Managed install &amp; priority support</h2>
        <p>Prefer not to set it up yourself? For a flat price I will get you self-hosted and answer your questions directly — deployment, custom models, tuning, and debugging.</p>
        <div className="support-offer-grid">
          <div className="support-offer-card">
            <h3>Starter</h3>
            <p>Set up, installed and verified on your server or VPS, with a walkthrough. Includes one support session.</p>
          </div>
          <div className="support-offer-card">
            <h3>Priority support</h3>
            <p>Direct help for a month: config changes, model setup, bug triage, and advice.</p>
          </div>
          <div className="support-offer-card">
            <h3>Custom build</h3>
            <p>Add a model, an arena, a branded look, or hook up your own providers.</p>
          </div>
        </div>
        <div className="content-actions">
          <a className="btn btn-grad" href="mailto:support@chataiopensource.com?subject=Managed%20install">Book a managed install</a>
        </div>
      </section>

      <footer className="doc-footer">
        <p className="action-links">
          <Link className="text-link" href="/how-it-works">How it works</Link>
          <span className="separator">·</span>
          <Link className="text-link" href="/privacy">Privacy Policy</Link>
          <span className="separator">·</span>
          <Link className="text-link" href="/terms">Terms of Service</Link>
          <span className="separator">·</span>
          <Link className="text-link" href="/">Start a battle</Link>
        </p>
      </footer>
    </ContentPage>
  );
}
