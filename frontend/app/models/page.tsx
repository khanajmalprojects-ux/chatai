"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import type { CSSProperties } from "react";
import { ApiError, listModels } from "@/lib/api";
import { SkeletonCards } from "@/components/Skeleton";
import type { ModelSummary } from "@/lib/types";

const MAX_MODELS = 24;

function fmtPrice(v?: number | null): string {
  if (v == null) return "—";
  if (v === 0) return "Free";
  return `$${v.toFixed(2)}`;
}

export default function ModelsPage() {
  const [models, setModels] = useState<ModelSummary[]>([]);

  const providerHue = (provider: string) => {
    let h = 0;
    for (const c of provider) h = (h * 31 + c.charCodeAt(0)) % 360;
    return h;
  };
  const [q, setQ] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    setLoading(true);
    setError(null);
    listModels({ q })
      .then((r) => setModels(r.models))
      .catch((e) => setError(e instanceof ApiError ? e.message : "Failed to load models."))
      .finally(() => setLoading(false));
  }, [q]);

  return (
    <div>
      <div style={{ display: "flex", justifyContent: "space-between", alignItems: "flex-end", gap: 16 }}>
        <div>
          <h1>Models</h1>
          <p className="lead">Every model in the arena — browse, compare, and dive into a model's record.</p>
        </div>
        <div style={{ width: 220 }}>
          <label htmlFor="models-search" className="sr-only">Search models</label>
          <input id="models-search" className="input" placeholder="Search…" value={q} onChange={(e) => setQ(e.target.value)} />
        </div>
      </div>

      {error && <div className="error-banner mt" role="alert">{error}</div>}
      {loading && <SkeletonCards count={MAX_MODELS} />}

      <div className="grid grid-2 mt stagger">
        {models.map((m, i) => (
          <div
            key={m.id}
            className="card lift"
            style={{ display: "flex", flexDirection: "column", gap: 6, "--i": i } as CSSProperties}
          >
            <div style={{ display: "flex", alignItems: "center", gap: 8 }}>
              <span
                className="provider-dot"
                style={{ background: `hsl(${providerHue(m.provider)} 70% 52%)` }}
                aria-hidden="true"
              />
              <Link href={`/models/${m.id}`} style={{ fontSize: 16, fontWeight: 650, color: "var(--ink)" }}>
                {m.name}
              </Link>
            </div>
            <div className="small muted">{m.provider} · {m.license ?? "unknown license"}</div>
            <div className="meta-line">
              {m.ready && <span className="badge ok">Ready</span>}
              {m.input_price_per_1M === 0 && <span className="badge">Free</span>}
              {m.model_type && m.model_type !== "chat" && <span className="badge">{m.model_type}</span>}
              {m.supports_vision && <span className="badge">👁 vision</span>}
            </div>
            <div className="meta-line">
              {m.rating != null && <span>Elo <strong>{m.rating.toFixed(1)}</strong></span>}
              {m.context_length != null && <span>{m.context_length.toLocaleString()} ctx</span>}
              {m.total_battles != null && <span>{m.total_battles} battles</span>}
            </div>
            <div className="meta-line">
              <span>in {fmtPrice(m.input_price_per_1M)}/1M</span>
              <span>out {fmtPrice(m.output_price_per_1M)}/1M</span>
            </div>
          </div>
        ))}
      </div>

      {!loading && models.length === 0 && (
        <div className="muted center mt">No models match.</div>
      )}
    </div>
  );
}
