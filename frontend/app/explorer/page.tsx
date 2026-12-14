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
    <div>
      <div className="hero">
        <p className="small muted" style={{ textTransform: "uppercase", letterSpacing: "0.08em" }}>Model space</p>
        <h1>Model Explorer</h1>
        <p className="lead">Each dot is a model. The x-axis is cost ($ per 1M input tokens), the y-axis is Elo rating — so the top-left corner is the best quality-per-dollar territory.</p>
      </div>

      <div className="card lift">
        <div style={{ display: "flex", gap: 12, flexWrap: "wrap", alignItems: "center", justifyContent: "space-between", marginBottom: 8 }}>
          <div className="small muted" id="explorer-legend">
            {points.length} models plotted
          </div>
          <button
            type="button"
            className="btn btn-secondary btn-sm"
            aria-pressed={logScale}
            onClick={() => setLogScale((v) => !v)}
          >
            Log scale: {logScale ? "on" : "off"}
          </button>
        </div>

        {loading ? (
          <p className="muted">Loading models…</p>
        ) : error ? (
          <p className="error-banner">{error}</p>
        ) : points.length === 0 ? (
          <p className="muted">No models with price and rating data to plot.</p>
        ) : (
          <svg viewBox={`0 0 ${W} ${H}`} role="img" aria-label="Scatter plot of model Elo rating versus input price" style={{ width: "100%", height: "auto", display: "block" }}
            onMouseMove={(e) => {
              const rect = e.currentTarget.getBoundingClientRect();
              const px = ((e.clientX - rect.left) / rect.width) * W;
              const py = ((e.clientY - rect.top) / rect.height) * H;
              const hit = points.find((p) => Math.hypot(p.x - px, p.y - py) < 14);
              const tip = document.getElementById("explorer-tip");
              if (tip && hit) {
                tip.textContent = `${hit.m.name} — ${hit.m.rating ?? hit.m.elo_rating} Elo · $${hit.m.input_price_per_1M}/1M`;
                tip.style.opacity = "1";
                tip.style.left = `${Math.min(px + 14, W - 260)}px`;
                tip.style.top = `${Math.max(py - 28, 0)}px`;
                tip.classList.add("explorer-tip-active");
              } else if (tip) {
                tip.style.opacity = "0";
                tip.classList.remove("explorer-tip-active");
              }
            }}
          >
            {[0, 0.25, 0.5, 0.75, 1].map((f) => (
              <g key={f}>
                <line x1={PAD.l + f * (W - PAD.l - PAD.r)} y1={PAD.t} x2={PAD.l + f * (W - PAD.l - PAD.r)} y2={H - PAD.b} stroke="var(--border)" strokeWidth={1} />
                <text x={PAD.l + f * (W - PAD.l - PAD.r)} y={H - PAD.b + 18} textAnchor="middle" className="small muted" style={{ fontSize: 11, fill: "var(--muted)" }}>
                  {xTickLabel(f)}
                </text>
              </g>
            ))}
            {yTicks.map((f) => (
              <g key={f}>
                <line x1={PAD.l} y1={PAD.t + f * (H - PAD.t - PAD.b)} x2={W - PAD.r} y2={PAD.t + f * (H - PAD.t - PAD.b)} stroke="var(--border)" strokeWidth={1} />
                <text x={PAD.l - 8} y={PAD.t + f * (H - PAD.t - PAD.b) + 4} textAnchor="end" style={{ fontSize: 11, fill: "var(--muted)" }}>
                  {yTickLabel(f)}
                </text>
              </g>
            ))}
            <text x={(PAD.l + W - PAD.r) / 2} y={H - 4} textAnchor="middle" className="small muted" style={{ fontSize: 11, fill: "var(--muted)" }}>
              Input price ($ / 1M tokens) {logScale ? "(log scale)" : ""}
            </text>
            <text x={14} y={(PAD.t + H - PAD.b) / 2} textAnchor="middle" transform={`rotate(-90 14 ${(PAD.t + H - PAD.b) / 2})`} style={{ fontSize: 11, fill: "var(--muted)" }}>
              Elo rating
            </text>

            {points.map(({ m, x, y }) => (
              <g key={m.id}>
                <circle cx={x} cy={y} r={6} fill="var(--accent-2)" opacity={0.85}>
                  <title>{`${m.name} — ${m.rating ?? m.elo_rating} Elo · $${m.input_price_per_1M}/1M`}</title>
                </circle>
                <text x={x + 8} y={y + 3} style={{ fontSize: 10, fill: "var(--muted)" }}>
                  {m.name}
                </text>
              </g>
            ))}

            <text id="explorer-tip" style={{ fontSize: 11, fill: "var(--ink)", opacity: 0, pointerEvents: "none", transition: "opacity 0.1s" }}>
              <tspan id="explorer-tip-inner"></tspan>
            </text>
          </svg>
        )}
      </div>
    </div>
  );
}
