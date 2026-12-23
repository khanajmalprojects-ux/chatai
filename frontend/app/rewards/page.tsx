"use client";

import { useCallback, useEffect, useState } from "react";

interface RewardsReport {
  ok: boolean;
  member_id: string;
  points: number;
  total_points: number;
  pool_usd_cents: number;
  share_usd_cents: number;
  estimate: boolean;
}

export default function RewardsPage() {
  const [report, setReport] = useState<RewardsReport | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [memberId, setMemberId] = useState("");

  const load = useCallback(() => {
    const mid = memberId.trim();
    if (!mid) return;
    setLoading(true);
    fetch(`/api/rewards.php?member_id=${encodeURIComponent(mid)}`)
      .then((r) => {
        if (!r.ok) throw new Error(`Rewards lookup failed (${r.status})`);
        return r.json();
      })
      .then((d: RewardsReport) => setReport(d))
      .catch((e) => setError(e instanceof Error ? e.message : "Failed to load rewards."))
      .finally(() => setLoading(false));
  }, [memberId]);

  useEffect(() => {
    // Try to resume an existing member id from localStorage.
    const stored = typeof localStorage !== "undefined" ? localStorage.getItem("arena-rewards-member") : null;
    if (stored) setMemberId(stored);
  }, []);

  const saveMember = (mid: string) => {
    try { localStorage.setItem("arena-rewards-member", mid); } catch { /* noop */ }
    setMemberId(mid);
    load();
  };

  const record = (kind: string) => {
    const mid = memberId.trim();
    if (!mid) return;
    fetch("/api/rewards.php", {
      method: "POST",
      headers: { "content-type": "application/json" },
      body: JSON.stringify({ action: "record", member_id: mid, kind }),
    })
      .then((r) => r.json())
      .then(() => load())
      .catch(() => setError("Could not record activity."));
  };

  const usd = (cents: number) => (cents / 100).toFixed(2);

  return (
    <div className="lm-container">
      <div className="lm-page-header">
        <h1 className="lm-page-title">Community Rewards</h1>
        <p className="lm-page-sub">
          Earn points for browsing, battling, voting, and sharing. Your share of
          the monthly ad pool grows with your points.
        </p>
      </div>

      {error && <div className="lm-error" role="alert">{error}</div>}

      <div className="lm-rewards-card">
        <div className="lm-rewards-member">
          <label htmlFor="rewards-member" className="sr-only">Member id</label>
          <input
            id="rewards-member"
            className="lm-rewards-input"
            placeholder="Enter your member id"
            value={memberId}
            onChange={(e) => setMemberId(e.target.value)}
          />
          <button
            className="lm-send"
            onClick={() => saveMember(memberId)}
            disabled={!memberId.trim()}
          >
            Look up
          </button>
        </div>

        {loading && <p className="lm-muted">Loading…</p>}

        {report && (
          <>
            <div className="lm-rewards-stats">
            <div className="lm-stat">
              <div className="lm-stat-value">{report.points}</div>
              <div className="lm-stat-label">Your points</div>
            </div>
            <div className="lm-stat">
              <div className="lm-stat-value">{report.total_points}</div>
              <div className="lm-stat-label">Total points (all members)</div>
            </div>
            <div className="lm-stat">
              <div className="lm-stat-value">${usd(report.share_usd_cents)}</div>
              <div className="lm-stat-label">Estimated share of pool</div>
            </div>
            <div className="lm-stat">
              <div className="lm-stat-value">${usd(report.pool_usd_cents)}</div>
              <div className="lm-stat-label">Monthly ad pool</div>
            </div>
          </div>

          <p className="lm-muted">
            Your share = (your points ÷ total points) × pool. Points are a
            goodwill claim, not a currency.
          </p>

          <div className="lm-rewards-actions">
            <button
              className="lm-next-btn"
              onClick={() => record("view")}
              disabled={loading}
            >
              Record a view (+1)
            </button>
            <button
              className="lm-next-btn"
              onClick={() => record("battle")}
              disabled={loading}
            >
              Record a battle (+3)
            </button>
            <button
              className="lm-next-btn"
              onClick={() => record("vote")}
              disabled={loading}
            >
              Record a vote (+5)
            </button>
            <button
              className="lm-next-btn"
              onClick={() => record("share")}
              disabled={loading}
            >
              Record a share (+2)
            </button>
          </div>
          </>
        )}
      </div>

      <div className="lm-rewards-how">
        <h3>How it works</h3>
        <ul>
          <li>View a page → +1 point</li>
          <li>Run a battle → +3 points</li>
          <li>Vote on a battle → +5 points</li>
          <li>Share a battle → +2 points</li>
        </ul>
        <p className="lm-muted">
          Member ids are anonymous device ids — there are no accounts. Points
          are stored locally under your member id; keep it somewhere safe if you
          want to resume later.
        </p>
      </div>
    </div>
  );
}
