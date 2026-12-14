"use client";

import Link from "next/link";
import { useParams } from "next/navigation";
import { useEffect, useState } from "react";
import type { CSSProperties } from "react";
import { ApiError, getModel } from "@/lib/api";
import type { ModelDetail } from "@/lib/types";

export default function ModelDetailPage() {
  const { id } = useParams<{ id: string }>();
  const modelId = Number(id);
  const [model, setModel] = useState<ModelDetail | null>(null);

  const providerHue = (provider: string) => {
    let h = 0;
    for (const c of provider) h = (h * 31 + c.charCodeAt(0)) % 360;
    return h;
  };
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!modelId) return;
    getModel(modelId)
      .then(setModel)
      .catch((e) => setError(e instanceof ApiError ? e.message : "Failed to load model."));
  }, [modelId]);

  if (error) return <div className="error-banner">{error}</div>;
  if (!model) return <div className="loading"><span className="spinner" /> Loading…</div>;

  const outcomeLabel = (o: string) =>
    o === "win" ? "W" : o === "loss" ? "L" : o === "tie" ? "T" : o === "both_bad" ? "✗" : "—";

  return (
    <div>
      <Link href="/models" className="small">← All models</Link>

      <div className="card lift mt">
        <div style={{ display: "flex", justifyContent: "space-between", alignItems: "flex-start", flexWrap: "wrap", gap: 12 }}>
          <div>
            <div style={{ display: "flex", alignItems: "center", gap: 10 }}>
              <span
                className="provider-dot"
                style={{ width: 14, height: 14, background: model.provider ? `hsl(${providerHue(model.provider)} 70% 52%)` : undefined }}
                aria-hidden
              />
              <h1>{model.name}</h1>
            </div>
            <div className="small muted">
              {model.provider} · {model.organization} · {model.license ?? "unknown license"}
            </div>
          </div>
          <div style={{ textAlign: "right" }}>
            <div className="grad-text" style={{ fontSize: 32, fontWeight: 750 }}>
              {model.rating?.toFixed(1)}
            </div>
            <div className="small muted">Elo · rank {model.rank} of {model.total_models}</div>
          </div>
        </div>

        <div className="meta-line mt" style={{ columnGap: 8, rowGap: 8 }}>
          {model.ready && <span className="badge ok">Ready</span>}
          {model.input_price_per_1M === 0 && <span className="badge">Free</span>}
          {model.total_battles != null && <span>{model.total_battles} battles</span>}
          {model.wins != null && <span>{model.wins}W</span>}
          {model.losses != null && <span>{model.losses}L</span>}
          {model.ties != null && <span>{model.ties}T</span>}
          {model.win_rate != null && <span>{model.win_rate.toFixed(1)}% win rate</span>}
          {model.context_length != null && <span>{model.context_length.toLocaleString()} context</span>}
          {model.bt_rating != null && <span>BT {model.bt_rating.toFixed(1)}</span>}
          {model.supports_vision && <span className="badge">👁 vision</span>}
        </div>
      </div>

      {(model.categories ?? []).length > 0 && (
        <div className="card mt">
          <h3>Category standings</h3>
          <div className="grid stagger" style={{ gridTemplateColumns: "repeat(auto-fill, minmax(180px,1fr))" }}>
            {model.categories.map((c, i) => (
              <div
                key={c.category}
                className="card lift"
                style={{ padding: 12, "--i": i } as CSSProperties}
              >
                <div className="small muted">{c.category}</div>
                <div className="grad-text" style={{ fontSize: 22, fontWeight: 700 }}>{c.rating.toFixed(1)}</div>
                <div className="small muted">{c.battles} battles · {c.wins}W/{c.losses}L/{c.ties}T</div>
              </div>
            ))}
          </div>
        </div>
      )}

      {(model.recent_battles ?? []).length > 0 && (
        <div className="card mt">
          <h3>Recent battles</h3>
          <div className="table-wrap">
            <table className="board">
              <thead>
                <tr><th>Outcome</th><th>Opponent</th><th>Category</th></tr>
              </thead>
              <tbody>
                {model.recent_battles.map((b) => (
                  <tr key={b.id}>
                    <td><span className="pill">{outcomeLabel(b.outcome)}</span></td>
                    <td>{b.opponent}</td>
                    <td className="muted">{b.category}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}
    </div>
  );
}
