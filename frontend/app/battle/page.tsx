"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { ApiError } from "@/lib/api";

interface ModelSide {
  id: number | null;
  name: string;
  provider: string;
  org: string;
  license: string | null;
}

interface Turn {
  index: number;
  prompt: string;
  response_a: string;
  response_b: string;
  error_a: string | null;
  error_b: string | null;
  images_a: string[];
  images_b: string[];
}

interface BattlePayload {
  ok: boolean;
  battle_id: number;
  voted: boolean;
  arena: string;
  category: string;
  prompt: string;
  model_a: ModelSide;
  model_b: ModelSide;
  winner: string | null;
  turns: Turn[];
}

export default function BattlePage({ searchParams }: { searchParams: { [key: string]: string } }) {
  const id = Number(searchParams.id ?? 0);
  const [data, setData] = useState<BattlePayload | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!id) {
      setError("No battle id provided.");
      setLoading(false);
      return;
    }
    fetch(`/api/battle.php?id=${id}`)
      .then((r) => {
        if (!r.ok) throw new ApiError(r.status, `Battle not found (${r.status})`);
        return r.json();
      })
      .then((d: BattlePayload) => setData(d))
      .catch((e) => setError(e instanceof ApiError ? e.message : "Failed to load battle."))
      .finally(() => setLoading(false));
  }, [id]);

  if (loading) return (
    <div className="lm-container" style={{ padding: 40, textAlign: "center" }}>
      <p className="lm-muted">Loading battle…</p>
    </div>
  );

  if (error) return (
    <div className="lm-container" style={{ padding: 40, textAlign: "center" }}>
      <p className="lm-error" role="alert">{error}</p>
      <Link href="/" className="lm-next-btn">Start a new battle</Link>
    </div>
  );

  if (!data) return null;

  const winnerLabel = (w: string | null): string => {
    switch (w) {
      case "a": return "Model A won";
      case "b": return "Model B won";
      case "tie": return "Tie";
      case "both_bad": return "Both bad";
      default: return data.voted ? "No verdict" : "Not yet voted";
    }
  };

  return (
    <div className="lm-container">
      <div className="lm-page-header">
        <h1 className="lm-page-title">Battle #{data.battle_id}</h1>
        <p className="lm-page-sub">
          {data.arena} arena · {data.category} · {data.voted ? "Voted" : "Not yet voted"}
        </p>
      </div>

      {error && <div className="lm-error" role="alert">{error}</div>}

      <div className="lm-battle-grid">
        <div className={`lm-col ${data.winner === "a" ? "lm-col-winner" : ""}`}>
          <div className="lm-col-header">
            <span className="lm-col-label">{data.model_a.name}</span>
            {data.winner === "a" && <span className="lm-winner-tag">Winner</span>}
            <span className="lm-reveal-provider">{data.model_a.provider}</span>
          </div>
          <div className="lm-col-body" aria-label="Model A response">
            {data.turns.map((t) => (
              <div key={t.index} className="lm-turn">
                <div className="lm-turn-prompt">{t.prompt}</div>
                <div className="lm-turn-response" dangerouslySetInnerHTML={{ __html: t.response_a }} />
                {t.error_a && <div className="lm-error" role="alert">{t.error_a}</div>}
              </div>
            ))}
          </div>
        </div>
        <div className={`lm-col ${data.winner === "b" ? "lm-col-winner" : ""}`}>
          <div className="lm-col-header">
            <span className="lm-col-label">{data.model_b.name}</span>
            {data.winner === "b" && <span className="lm-winner-tag">Winner</span>}
            <span className="lm-reveal-provider">{data.model_b.provider}</span>
          </div>
          <div className="lm-col-body" aria-label="Model B response">
            {data.turns.map((t) => (
              <div key={t.index} className="lm-turn">
                <div className="lm-turn-prompt">{t.prompt}</div>
                <div className="lm-turn-response" dangerouslySetInnerHTML={{ __html: t.response_b }} />
                {t.error_b && <div className="lm-error" role="alert">{t.error_b}</div>}
              </div>
            ))}
          </div>
        </div>
      </div>

      <div className="lm-verdict" style={{ marginTop: 24, padding: 16, border: "1px solid var(--border)", borderRadius: 8, background: "var(--surface-2)" }}>
        <strong>Verdict:</strong> {winnerLabel(data.winner)}
      </div>

      <div className="lm-share" style={{ marginTop: 24, display: "flex", gap: 8, alignItems: "center" }}>
        <span className="lm-muted">Share this battle:</span>
        <input
          readOnly
          className="lm-share-input"
          value={typeof window !== "undefined" ? window.location.href : ""}
        />
        <button className="lm-send" onClick={() => {
          navigator.clipboard.writeText(typeof window !== "undefined" ? window.location.href : "");
        }}>
          Copy link
        </button>
      </div>

      <div style={{ marginTop: 24 }}>
        <Link href="/" className="lm-next-btn">Start a new battle</Link>
        <Link href={`/leaderboard`} className="lm-next-btn" style={{ marginLeft: 8 }}>View leaderboard</Link>
      </div>
    </div>
  );
}
