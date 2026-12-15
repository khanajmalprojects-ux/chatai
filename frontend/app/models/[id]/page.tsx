"use client";

import Link from "next/link";
import { useParams } from "next/navigation";
import { useEffect, useState } from "react";
import { ApiError, getModel } from "@/lib/api";
import type { ModelDetail } from "@/lib/types";

export default function ModelDetailPage() {
  const { id } = useParams<{ id: string }>();
  const modelId = Number(id);
  const [model, setModel] = useState<ModelDetail | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!modelId) return;
    getModel(modelId)
      .then(setModel)
      .catch((e) => setError(e instanceof ApiError ? e.message : "Failed to load model."));
  }, [modelId]);

  if (error) return <div className="lm-container"><div className="lm-error" role="alert">{error}</div></div>;
  if (!model) return <div className="lm-container lm-center-page"><div className="lm-skeleton" /></div>;

  const outcomeLabel = (o: string) =>
    o === "win" ? "W" : o === "loss" ? "L" : o === "tie" ? "T" : o === "both_bad" ? "✗" : "—";

  return (
    <div className="lm-container">
      <Link href="/models" className="lm-back-link">← All models</Link>

      <div className="lm-model-detail">
        <div className="lm-model-detail-header">
          <div className="lm-model-detail-info">
            <h1 className="lm-model-detail-name">{model.name}</h1>
            <div className="lm-model-detail-sub">
              {model.provider} · {model.organization} · {model.license ?? "unknown license"}
            </div>
            <div className="lm-model-detail-badges">
              {model.ready && <span className="lm-ready-badge">Ready</span>}
              {model.input_price_per_1M === 0 && <span className="lm-free-badge">Free</span>}
              {model.supports_vision && <span className="lm-vision-badge">Vision</span>}
            </div>
          </div>
          <div className="lm-model-detail-rating">
            <div className="lm-model-detail-elo">{model.rating?.toFixed(1)}</div>
            <div className="lm-model-detail-rank">Elo · rank {model.rank} of {model.total_models}</div>
          </div>
        </div>

        <div className="lm-model-detail-stats">
          {model.total_battles != null && <span className="lm-stat"><strong>{model.total_battles.toLocaleString()}</strong> battles</span>}
          {model.wins != null && <span className="lm-stat"><strong>{model.wins}</strong> W</span>}
          {model.losses != null && <span className="lm-stat"><strong>{model.losses}</strong> L</span>}
          {model.ties != null && <span className="lm-stat"><strong>{model.ties}</strong> T</span>}
          {model.win_rate != null && <span className="lm-stat"><strong>{model.win_rate.toFixed(1)}%</strong> win rate</span>}
          {model.context_length != null && <span className="lm-stat"><strong>{model.context_length.toLocaleString()}</strong> context</span>}
        </div>
      </div>

      {(model.categories ?? []).length > 0 && (
        <section className="lm-section">
          <h2 className="lm-section-title">Category standings</h2>
          <div className="lm-cat-grid">
            {model.categories.map((c) => (
              <div key={c.category} className="lm-cat-card">
                <div className="lm-cat-name">{c.category}</div>
                <div className="lm-cat-rating">{c.rating.toFixed(1)}</div>
                <div className="lm-cat-meta">{c.battles} battles · {c.wins}W/{c.losses}L/{c.ties}T</div>
              </div>
            ))}
          </div>
        </section>
      )}

      {(model.recent_battles ?? []).length > 0 && (
        <section className="lm-section">
          <h2 className="lm-section-title">Recent battles</h2>
          <div className="lm-table-wrap">
            <table className="lm-board">
              <thead>
                <tr><th>Outcome</th><th>Opponent</th><th>Category</th></tr>
              </thead>
              <tbody>
                {model.recent_battles.map((b) => (
                  <tr key={b.id}>
                    <td><span className={`lm-outcome ${b.outcome}`}>{outcomeLabel(b.outcome)}</span></td>
                    <td>{b.opponent}</td>
                    <td className="lm-muted">{b.category}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </section>
      )}
    </div>
  );
}
