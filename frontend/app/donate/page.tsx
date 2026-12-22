"use client";

import { useState } from "react";
import ContentPage from "@/components/ContentPage";
import Link from "next/link";

type RazorpayOrder = { order_id: string; amount: number; currency: string };
type RazorpayCheckout = new (options: Record<string, unknown>) => { open(): void };
type RazorpayWindow = Window & {
  Razorpay?: RazorpayCheckout;
  __RAZORPAY_KEY_ID?: string;
};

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

function loadRazorpay() {
  return new Promise<void>((resolve) => {
    if ((window as RazorpayWindow).Razorpay) { resolve(); return; }
    const s = document.createElement("script");
    s.src = "https://checkout.razorpay.com/v1/checkout.js";
    s.onload = () => resolve();
    s.onerror = () => resolve();
    document.head.appendChild(s);
  });
}

export default function DonatePage() {
  const [amount, setAmount] = useState(10000); // paise (₹100)
  const [email, setEmail] = useState("");
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState("");
  const [err, setErr] = useState("");

  const donate = async () => {
    setErr("");
    setMsg("");
    setBusy(true);
    try {
      await loadRazorpay();
      const rzp = (window as RazorpayWindow).Razorpay;
      if (!rzp) throw new Error("Razorpay did not load.");

      const order: RazorpayOrder = await postJson("/api/create-order.php", {
        amount,
        currency: "INR",
        email: email || undefined,
      });

      const opts = {
        key: (window as RazorpayWindow).__RAZORPAY_KEY_ID ?? process.env.NEXT_PUBLIC_RAZORPAY_KEY_ID ?? "",
        order_id: order.order_id,
        amount: order.amount,
        currency: order.currency,
        name: "Chatai OpenSource",
        description: "Support the arena",
        prefill: email ? { email } : {},
        theme: { color: "#111827" },
        modal: {
          ondismiss: () => setBusy(false),
        },
        handler: async (response: { razorpay_order_id: string; razorpay_payment_id: string; razorpay_signature: string }) => {
          try {
            await postJson("/api/verify-payment.php", response);
            setMsg("Thank you for supporting Chatai OpenSource!");
          } catch (vErr) {
            setErr(vErr instanceof Error ? vErr.message : "Payment verification failed.");
          } finally {
            setBusy(false);
          }
        },
      };
      new rzp(opts).open();
    } catch (e) {
      setErr(e instanceof Error ? e.message : "Something went wrong.");
      setBusy(false);
    }
  };

  return (
    <ContentPage
      eyebrow="Support"
      title="Support the arena"
      lede="Chatai OpenSource is free and open source. If it has been useful to you, a one-time gift helps cover hosting, model API costs, and maintenance. Any amount is appreciated — no subscription, no account required."
    >
      <section className="content-section">
        <h2>One-time gift</h2>
        <p>Pick an amount or enter your own. All gifts are processed via Razorpay (INR) or card (Stripe).</p>

        <div className="donation-amounts" style={{ display: "flex", gap: 10, flexWrap: "wrap", marginBottom: 16 }}>
          {[10000, 25000, 50000, 100000].map((p) => (
            <button
              key={p}
              type="button"
              className={`btn ${amount === p ? "btn-grad" : "btn-ghost"}`}
              onClick={() => setAmount(p)}
            >
              ₹{(p / 100).toFixed(0)}
            </button>
          ))}
        </div>

        <input
          type="number"
          min={1}
          value={amount > 0 ? amount / 100 : ""}
          onChange={(e) => {
            const raw = e.target.value.trim();
            if (raw === "") {
              setAmount(0);
              return;
            }
            const val = Number(raw);
            if (Number.isFinite(val) && val >= 0) {
              setAmount(Math.round(val * 100));
            }
          }}
          style={{ width: 120, marginBottom: 12 }}
          className="select"
        />
        <span className="doc-note">₹{(amount / 100).toFixed(amount % 100 === 0 ? 0 : 2)}</span>

        <input
          type="email"
          placeholder="Your email (optional, for receipt)"
          value={email}
          onChange={(e) => setEmail(e.target.value)}
          style={{ width: "100%", maxWidth: 320, marginTop: 10 }}
          className="select"
        />

        <div className="content-actions" style={{ marginTop: 16 }}>
          <button className="btn btn-grad" onClick={donate} disabled={busy || amount < 100}>
            {busy ? "Processing…" : "Donate"}
          </button>
        </div>

        {msg && <p className="doc-note" style={{ color: "var(--ok)" }}>{msg}</p>}
        {err && <p className="error-banner" style={{ marginTop: 10 }}>{err}</p>}
      </section>

      <section className="content-section">
        <h2>Other ways to help</h2>
        <ul className="doc-list" style={{ listStyle: "none", padding: 0 }}>
          <li style={{ marginBottom: 8 }}>
            <Link className="text-link" href="/support">
              Sign up for a free account →
            </Link>{" "}
            — carry unlimited chats across devices.
          </li>
          <li style={{ marginBottom: 8 }}>
            <a className="text-link" target="_blank" rel="noopener noreferrer"
               href="https://github.com/chataiopensource/chataiopensource">
              Star the repo on GitHub →
            </a>{" "}
            — helps the project get visibility.
          </li>
          <li>
            <a className="text-link" target="_blank" rel="noopener noreferrer"
               href="https://discord.gg/chataiopensource">
              Join the community Discord →
            </a>{" "}
            — get answers, share prompts, and help others.
          </li>
        </ul>
      </section>

      <footer className="doc-footer">
        <p className="action-links">
          <Link className="text-link" href="/support">Support page</Link>
          <span className="separator">·</span>
          <Link className="text-link" href="/privacy">Privacy Policy</Link>
          <span className="separator">·</span>
          <Link className="text-link" href="/">Back to the arena</Link>
        </p>
      </footer>
    </ContentPage>
  );
}
