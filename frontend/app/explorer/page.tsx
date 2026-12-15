"use client";

import { useEffect, useMemo, useState } from "react";
import type { ModelSummary } from "@/lib/types";

const W = 780;
const H = 460;
const PAD = { l: 46, r: 16, t: 14, b: 44 };

export default function ExplorerPage() {
  const [models, setModels] = useState<ModelSummary[]>([]);
  const [logScale, setLogScale] = useState(false);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    fetch("/api/models.php")
      .then((r) => r.json())
      .then((d) => {
        const ms = (d?.models ?? []) as ModelSummary[];
        setModels(ms);
        setLoading(false);
      })
      .catch(() => {
        setError("Could not load models.");
        setLoading(false);
      });
  }, []);

  const points = useMemo(() => {
    const priced = models.filter(
      (m) =>
        typeof m.input_price_per_1M === "number" &&
        m.input_price_per_1M !== null &&
        (typeof m.rating === "number" || typeof m.elo_rating === "number"),
    );
    if (priced.length === 0) return [];

    const xs = priced.map((m) => m.input_price_per_1M as number);
    const maxPrice = Math.max(...xs);
    const finitePrice = maxPrice > 0 ? maxPrice : 1;

    const rating = (m: ModelSummary) => (m.rating ?? m.elo_rating ?? 1000) as number;
    const ys = priced.map(rating);
    const minY = Math.min(...ys);
    const maxY = Math.max(...ys);
    const rangeY = maxY - minY || 1;

    const x = (price: number) => {
      const v = logScale ? Math.log10(1 + price) : price;
      const vMax = logScale ? Math.log10(1 + finitePrice) : finitePrice;
      return PAD.l + (v / vMax) * (W - PAD.l - PAD.r);
    };
    const y = (r: number) => PAD.t + (1 - (r - minY) / rangeY) * (H - PAD.t - PAD.b);

    return priced.map((m) => ({ m, x: x(m.input_price_per_1M as number), y: y(rating(m)) }));
  }, [models, logScale]);

  const maxPrice = models.reduce((mx, m) => Math.max(mx, typeof m.input_price_per_1M === "number" ? (m.input_price_per_1M as number) : 0), 0);
  const yTicks = [0, 0.25, 0.5, 0.75, 1];
  const xTicks = [0, 0.25, 0.5, 0.75, 1];

  const ratingMax = Math.max(...models.map((m) => (m.rating ?? m.elo_rating ?? 1000) as number));
  const ratingMin = Math.min(...models.map((m) => (m.rating ?? m.elo_rating ?? 1000) as number));

  const yTickLabel = (f: number) => Math.round(ratingMin + f * (ratingMax - ratingMin));
  const xTickLabel = (f: number) => (f * maxPrice).toFixed(f * maxPrice < 0.1 ? 3 : 2);

  return (
    <div className="lm-container">
      <div className="lm-page-header">
        <span className="lm-kicker">Model space</span>
        <h1 className="lm-page-title">Model Explorer</h1>
        <p className="lm-page-sub">
          Each dot is a model. The x-axis is cost ($ per 1M input tokens), the y-axis is Elo rating — top-left is the best quality-per-dollar territory.
        </p>
      </div>

      <div className="lm-explorer-card">
        <div className="lm-explorer-header">
          <span className="lm-explorer-legend">{points.length} models plotted</span>
          <button
            type="button"
            className={`lm-log-toggle ${logScale ? "active" : ""}`}
            aria-pressed={logScale}
            onClick={() => setLogScale((v) => !v)}
          >
            Log scale: {logScale ? "on" : "off"}
          </button>
        </div>

        {loading ? (
          <div className="lm-explorer-loading">Loading models…</div>
        ) : error ? (
          <div className="lm-error" role="alert">{error}</div>
        ) : points.length === 0 ? (
          <div className="lm-explorer-loading">No models with price and rating data to plot.</div>
        ) : (
          <svg
            viewBox={`0 0 ${W} ${H}`}
            role="img"
            aria-label="Scatter plot of model Elo rating versus input price"
            className="lm-explorer-svg"
            onMouseMove={(e) => {
              const rect = e.currentTarget.getBoundingClientRect();
              const px = ((e.clientX - rect.left) / rect.width) * W;
              const py = ((e.clientY - rect.top) / rect.height) * H;
              const hit = points.find((p) => Math.hypot(p.x - px, p.y - py) < 14);
              const tip = document.getElementById("explorer-tip") as unknown as SVGTextElement | null;
              if (tip && hit) {
                const inner = document.getElementById("explorer-tip-inner") as unknown as SVGTSpanElement | null;
                if (inner) inner.textContent = `${hit.m.name} — ${hit.m.rating ?? hit.m.elo_rating} Elo · $${hit.m.input_price_per_1M}/1M`;
                tip.setAttribute("opacity", "1");
                tip.setAttribute("x", String(Math.min(px + 14, W - 260)));
                tip.setAttribute("y", String(Math.max(py - 28, 0)));
              } else if (tip) {
                tip.setAttribute("opacity", "0");
              }
            }}
          >
            {[0, 0.25, 0.5, 0.75, 1].map((f) => (
              <g key={f}>
                <line x1={PAD.l + f * (W - PAD.l - PAD.r)} y1={PAD.t} x2={PAD.l + f * (W - PAD.l - PAD.r)} y2={H - PAD.b} stroke="var(--border)" strokeWidth={1} />
                <text x={PAD.l + f * (W - PAD.l - PAD.r)} y={H - PAD.b + 18} textAnchor="middle" className="lm-svg-tick">
                  {xTickLabel(f)}
                </text>
              </g>
            ))}
            {yTicks.map((f) => (
              <g key={f}>
                <line x1={PAD.l} y1={PAD.t + f * (H - PAD.t - PAD.b)} x2={W - PAD.r} y2={PAD.t + f * (H - PAD.t - PAD.b)} stroke="var(--border)" strokeWidth={1} />
                <text x={PAD.l - 8} y={PAD.t + f * (H - PAD.t - PAD.b) + 4} textAnchor="end" className="lm-svg-tick">
                  {yTickLabel(f)}
                </text>
              </g>
            ))}
            <text x={(PAD.l + W - PAD.r) / 2} y={H - 4} textAnchor="middle" className="lm-svg-axis">
              Input price ($ / 1M tokens) {logScale ? "(log scale)" : ""}
            </text>
            <text x={14} y={(PAD.t + H - PAD.b) / 2} textAnchor="middle" transform={`rotate(-90 14 ${(PAD.t + H - PAD.b) / 2})`} className="lm-svg-axis">
              Elo rating
            </text>

            {points.map(({ m, x, y }) => (
              <g key={m.id}>
                <circle cx={x} cy={y} r={5} fill="var(--ink)" opacity={0.75}>
                  <title>{`${m.name} — ${m.rating ?? m.elo_rating} Elo · $${m.input_price_per_1M}/1M`}</title>
                </circle>
                <text x={x + 8} y={y + 3} className="lm-svg-dot-label">
                  {m.name}
                </text>
              </g>
            ))}

            <text id="explorer-tip" className="lm-svg-tip" opacity={0}>
              <tspan id="explorer-tip-inner"></tspan>
            </text>
          </svg>
        )}
      </div>
    </div>
  );
}
