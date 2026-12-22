"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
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
    <div className="lm-container">
      <div className="lm-page-header">
        <h1 className="lm-page-title">Models</h1>
        <p className="lm-page-sub">Every model in the arena — browse, compare, and dive into a model&apos;s record.</p>
      </div>

      <div className="lm-lb-row">
        <label htmlFor="models-search" className="sr-only">Search models</label>
        <input
          id="models-search"
          className="lm-lb-search"
          placeholder="Search models…"
          value={q}
          onChange={(e) => setQ(e.target.value)}
          aria-label="Search models"
        />
      </div>

      {error && <div className="lm-error" role="alert">{error}</div>}
      {loading && <SkeletonCards count={MAX_MODELS} />}

      {!loading && (
        <div className="lm-model-grid">
          {models.map((m) => (
            <Link key={m.id} href={`/models/${m.id}`} className="lm-model-card">
              <div className="lm-model-card-top">
                <strong>{m.name}</strong>
                {m.ready && <span className="lm-ready-badge">Ready</span>}
              </div>
              <div className="lm-model-card-sub">{m.provider}</div>
              <div className="lm-model-card-meta">
                {m.rating != null && <span>Elo <strong>{m.rating.toFixed(1)}</strong></span>}
                {m.supports_vision && <span>Vision</span>}
                <span>{fmtPrice(m.input_price_per_1M)}/1M in</span>
                <span>{fmtPrice(m.output_price_per_1M)}/1M out</span>
              </div>
            </Link>
          ))}
        </div>
      )}

      {!loading && models.length === 0 && (
        <div className="lm-muted" style={{ textAlign: "center", padding: 40 }}>No models match.</div>
      )}
    </div>
  );
}
