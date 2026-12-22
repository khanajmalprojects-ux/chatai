"use client";

import { useEffect, useState } from "react";
import { ApiError, chat, fetchModels } from "@/lib/api";
import CopyButton from "@/components/CopyButton";
import type { ChatResult, ModelSummary } from "@/lib/types";

export default function ComparePage() {
  const [models, setModels] = useState<ModelSummary[]>([]);
  const [idA, setIdA] = useState<number>(0);
  const [idB, setIdB] = useState<number>(0);
  const [prompt, setPrompt] = useState("");
  const [loading, setLoading] = useState(false);
  const [result, setResult] = useState<ChatResult | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    fetchModels()
      .then((ms) => {
        setModels(ms);
        if (ms.length >= 2) {
          setIdA(ms[0].id);
          setIdB(ms[1].id);
        }
      })
      .catch(() => {});
  }, []);

  const send = async () => {
    if (loading || !prompt.trim() || !idA || !idB || idA === idB) {
      if (idA === idB && idA) setError("Pick two different models.");
      return;
    }
    setError(null);
    setLoading(true);
    setResult(null);
    try {
      const r = await chat({
        prompt,
        mode: "sidebyside",
        model_a_id: idA,
        model_b_id: idB,
        arena: "text",
        stream: false,
      });
      setResult(r);
    } catch (e) {
      setError(e instanceof ApiError ? e.message : "Request failed.");
    } finally {
      setLoading(false);
    }
  };

  return (
    <div className="lm-container">
      <div className="lm-page-header">
        <h1 className="lm-page-title">Compare</h1>
        <p className="lm-page-sub">Two named models side-by-side. Unranked — won&apos;t move the leaderboard.</p>
      </div>

      <div className="lm-compare-row">
        <select
          className="lm-model-select"
          value={idA}
          aria-label="Model A"
          onChange={(e) => setIdA(Number(e.target.value))}
          disabled={loading}
        >
          {models.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}
        </select>
        <select
          className="lm-model-select"
          value={idB}
          aria-label="Model B"
          onChange={(e) => setIdB(Number(e.target.value))}
          disabled={loading}
        >
          {models.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}
        </select>
      </div>

      <div className="lm-composer">
        <textarea
          id="cp"
          className="lm-prompt"
          placeholder="Enter your prompt"
          rows={4}
          value={prompt}
          aria-label="Enter your prompt"
          onChange={(e) => setPrompt(e.target.value)}
          onKeyDown={(e) => {
            if (e.key === "Enter" && !e.shiftKey) {
              e.preventDefault();
              send();
            }
          }}
          disabled={loading}
        />
        <div className="lm-composer-footer">
          <span className="lm-hint">⏎ Enter to compare</span>
          <button type="button" className="lm-send" onClick={send} disabled={loading}>
            {loading ? "…" : "Compare"}
          </button>
        </div>
      </div>

      {error && <div className="lm-error" role="alert" aria-live="polite">{error}</div>}

      {(loading || result) && (
        <div className="lm-battle-grid">
          <div className="lm-col">
            <div className="lm-col-header">
              <span className="lm-col-label">{result?.model_a.name ?? "Model A"}</span>
              {result?.turn.response_a && <CopyButton text={result.turn.response_a} label="A" />}
            </div>
            <div className="lm-col-body">
              {result?.turn.response_a ?? (loading ? <div className="lm-skeleton" aria-hidden="true" /> : null)}
            </div>
          </div>
          <div className="lm-col">
            <div className="lm-col-header">
              <span className="lm-col-label">{result?.model_b.name ?? "Model B"}</span>
              {result?.turn.response_b && <CopyButton text={result.turn.response_b} label="B" />}
            </div>
            <div className="lm-col-body">
              {result?.turn.response_b ?? (loading ? <div className="lm-skeleton" aria-hidden="true" /> : null)}
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
