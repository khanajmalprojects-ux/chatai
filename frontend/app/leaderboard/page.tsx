"use client";

import Link from "next/link";
import { useEffect, useRef, useState } from "react";
import { ApiError, fetchLeaderboard } from "@/lib/api";
import { SkeletonTable } from "@/components/Skeleton";
import type { LeaderboardResponse } from "@/lib/types";

export default function LeaderboardPage() {
  const [data, setData] = useState<LeaderboardResponse | null>(null);
  const [arena, setArena] = useState("text");
  const [category, setCategory] = useState("overall");
  const [q, setQ] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const debounceRef = useRef<ReturnType<typeof setTimeout> | undefined>(undefined);

  useEffect(() => {
    setLoading(true);
    setError(null);
    debounceRef.current = setTimeout(
      () =>
        fetchLeaderboard({ arena, category, q })
          .then(setData)
          .catch((e) => setError(e instanceof ApiError ? e.message : "Failed to load leaderboard."))
          .finally(() => setLoading(false)),
      300,
    );
    return () => clearTimeout(debounceRef.current);
  }, [arena, category, q]);

  const lbMaxRating = data ? Math.max(...data.models.map((x) => x.rating ?? 0), 1) : 1;
  const arenaTabs = data?.arenas ?? [];
  const cats = data?.categories ?? [];
  const tabs = cats.some((c) => c.slug === "overall")
    ? cats
    : [{ slug: "overall", label: "Overall" }, ...cats];
  const activeArena = arenaTabs.find((item) => item.slug === arena);
  const activeCategory = tabs.find((item) => item.slug === category);

  return (
    <div className="lm-container">
      <div className="lm-page-header">
        <h1 className="lm-page-title">Leaderboard</h1>
        <p className="lm-page-sub">
          Compare community-rated models across arenas. Rankings update as people vote.
        </p>
      </div>

      {arenaTabs.length > 0 && (
        <nav className="lm-arena-tabs" aria-label="Leaderboard arena">
          {arenaTabs.map((item) => (
            <button
              key={item.slug}
              type="button"
              className={`lm-arena-tab ${arena === item.slug ? "active" : ""}`}
              aria-pressed={arena === item.slug}
              onClick={() => {
                setArena(item.slug);
                setCategory("overall");
              }}
            >
              {item.label}
            </button>
          ))}
        </nav>
      )}

      {cats.length > 0 && (
        <nav className="lm-arena-tabs lm-category-tabs" aria-label="Leaderboard category">
          {tabs.map((c) => (
            <button
              key={c.slug}
              type="button"
              className={`lm-arena-tab ${category === c.slug ? "active" : ""}`}
              aria-pressed={category === c.slug}
              onClick={() => setCategory(c.slug)}
            >
              {c.label}
            </button>
          ))}
        </nav>
      )}

      <p className="lm-lb-scope" aria-live="polite">
        {activeArena?.label ?? "Text Arena"}
        {activeCategory ? ` · ${activeCategory.label}` : ""}
        {data ? ` · ${data.models.length.toLocaleString()} models` : ""}
      </p>

      <div className="lm-lb-row">
        <label htmlFor="lb-search" className="sr-only">Search models</label>
        <input
          id="lb-search"
          className="lm-lb-search"
          placeholder="Search models…"
          value={q}
          onChange={(e) => setQ(e.target.value)}
          aria-label="Search models"
        />
      </div>

      {error && <div className="lm-error" role="alert">{error}</div>}
      {loading && <SkeletonTable rows={10} />}

      {data && !loading && (
        <div className="lm-table-wrap">
          <table className="lm-board">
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
            <tbody>
              {data.models.map((m, i) => {
                const rankClass = i === 0 ? "rank top1" : i === 1 ? "rank top2" : i === 2 ? "rank top3" : "rank";
                return (
                  <tr key={m.id}>
                    <td className={rankClass}>{i + 1}</td>
                    <td><Link className="lm-model-link" href={`/models/${m.id}`}>{m.name}</Link></td>
                    <td className="lm-muted">{m.provider}</td>
                    <td>
                      <div className="lm-rating">{m.rating?.toFixed(1)}</div>
                      <div className="lm-rating-bar" style={{ marginTop: 4, width: 80 }}>
                        <span style={{ width: `${Math.max(6, ((m.rating ?? 0) / lbMaxRating) * 100)}%` }} />
                      </div>
                    </td>
                    <td className="lm-ci">
                      {m.rating_ci_low != null && m.rating_ci_high != null
                        ? `${m.rating_ci_low.toFixed(0)}–${m.rating_ci_high.toFixed(0)}`
                        : m.provisional
                          ? <span className="lm-provisional" title="More votes are needed for a confidence interval">Provisional</span>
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
            <div className="lm-muted" style={{ padding: 24, textAlign: "center" }}>No models.</div>
          )}
        </div>
      )}
    </div>
  );
}
