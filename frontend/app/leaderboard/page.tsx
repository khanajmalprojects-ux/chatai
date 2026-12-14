"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import type { CSSProperties } from "react";
import { ApiError, fetchLeaderboard } from "@/lib/api";
import { SkeletonTable } from "@/components/Skeleton";
import type { LeaderboardResponse } from "@/lib/types";

export default function LeaderboardPage() {
  const [data, setData] = useState<LeaderboardResponse | null>(null);
  const [category, setCategory] = useState("overall");
  const [q, setQ] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    setLoading(true);
    setError(null);
    fetchLeaderboard({ category, q })
      .then(setData)
      .catch((e) => setError(e instanceof ApiError ? e.message : "Failed to load leaderboard."))
      .finally(() => setLoading(false));
  }, [category, q]);

  return (
    <div>
      <div style={{ display: "flex", justifyContent: "space-between", alignItems: "flex-end", gap: 16, flexWrap: "wrap" }}>
        <div>
          <h1>Leaderboard</h1>
          <p className="lead">
            Elo ratings from head-to-head votes, with 95% bootstrap confidence intervals.
          </p>
        </div>
        <div style={{ width: 220 }}>
          <label htmlFor="lb-search" className="sr-only">Search models</label>
          <input
            id="lb-search"
            className="input"
            placeholder="Search models…"
            value={q}
            onChange={(e) => setQ(e.target.value)}
          />
        </div>
      </div>

      {(data?.categories ?? []).length > 0 && (
        <div className="chips mt">
          {(() => {
            const cats = data!.categories;
            const tabs = cats.some((c) => c.slug === "overall")
              ? cats
              : [{ slug: "overall", label: "Overall" }, ...cats];
            return tabs.map((c) => (
            <button
              key={c.slug}
              className={category === c.slug ? "pill accent" : "pill"}
              onClick={() => setCategory(c.slug)}
            >
              {c.label}
            </button>
            ));
          })()}
        </div>
      )}

      {error && <div className="error-banner mt" role="alert">{error}</div>}
      {loading && <SkeletonTable rows={10} />}

      {data && !loading && (
        <div className="table-wrap mt">
          <table className="board">
            <thead>
              <tr>
                <th>#</th>
                <th>Model</th>
                <th>Provider</th>
                <th>Elo</th>
                <th>CI (95%)</th>
                <th>Votes</th>
                <th>Win rate</th>
              </tr>
            </thead>
            <tbody className="stagger">
              {data.models.map((m, i) => {
                const maxRating = Math.max(...data.models.map((x) => x.rating ?? 0), 1);
                const rankClass =
                  i === 0 ? "rank top1" : i === 1 ? "rank top2" : i === 2 ? "rank top3" : "rank";
                const medal = i === 0 ? "🥇" : i === 1 ? "🥈" : i === 2 ? "🥉" : null;
                return (
                  <tr key={m.id} style={{ "--i": i } as CSSProperties}>
                    <td className={rankClass}>{medal ?? i + 1}</td>
                    <td>
                      <Link className="model-link" href={`/models/${m.id}`}>{m.name}</Link>
                    </td>
                    <td className="muted">{m.provider}</td>
                    <td>
                      <div className="rating">{m.rating?.toFixed(1)}</div>
                      <div className="rating-bar" style={{ marginTop: 4, width: 80 }}>
                        <span style={{ width: `${Math.max(6, ((m.rating ?? 0) / maxRating) * 100)}%` }} />
                      </div>
                    </td>
                    <td className="ci">
                      {m.rating_ci_low != null && m.rating_ci_high != null
                        ? `${m.rating_ci_low.toFixed(0)}–${m.rating_ci_high.toFixed(0)}`
                        : "—"}
                    </td>
                    <td>{m.votes}</td>
                    <td>{m.win_rate != null ? `${m.win_rate.toFixed(1)}%` : "—"}</td>
                  </tr>
                );
              })}
            </tbody>
          </table>
          {data.models.length === 0 && (
            <div className="muted center" style={{ padding: 24 }}>No models.</div>
          )}
        </div>
      )}
    </div>
  );
}
