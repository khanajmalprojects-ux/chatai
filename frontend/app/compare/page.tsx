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
    <div>
      <h1>Compare</h1>
      <p className="lead">Two named models side-by-side. This comparison is unranked — it won't move the leaderboard.</p>

      <div className="card mt">
        <div style={{ display: "grid", gap: 12, gridTemplateColumns: "1fr 1fr" }}>
          <div>
            <label className="field" htmlFor="ca">Model A</label>
            <select id="ca" className="select" value={idA} onChange={(e) => setIdA(Number(e.target.value))} disabled={loading}>
              {models.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}
            </select>
          </div>
          <div>
            <label className="field" htmlFor="cb">Model B</label>
            <select id="cb" className="select" value={idB} onChange={(e) => setIdB(Number(e.target.value))} disabled={loading}>
              {models.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}
            </select>
          </div>
        </div>
        <div className="mt">
          <label className="field" htmlFor="cp">Prompt</label>
          <textarea
            id="cp"
            className="textarea"
            placeholder="The same prompt for both models…"
            value={prompt}
            onChange={(e) => setPrompt(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === "Enter" && !e.shiftKey) {
                e.preventDefault();
                send();
              }
            }}
            disabled={loading}
          />
        </div>
        <div className="mt">
          <button className="btn btn-grad btn-glow" onClick={send} disabled={loading}>
            {loading ? "Working…" : "Compare"}
          </button>
        </div>
      </div>

      {error && <div className="error-banner mt">{error}</div>}

      {(loading || result) && (
        <div className="battle-grid mt">
          <div className="card battle-col">
            <div style={{ display: "flex", alignItems: "center", justifyContent: "space-between", gap: 10 }}>
              <span className="anon">{result?.model_a.name ?? "Model A"}</span>
              {result?.turn.response_a && <CopyButton text={result.turn.response_a} label="A" />}
            </div>
            <div className="response">
              {result?.turn.response_a ?? <span className="spinner" />}
              {loading && <span className="caret" />}
            </div>
          </div>
          <div className="card battle-col">
            <div style={{ display: "flex", alignItems: "center", justifyContent: "space-between", gap: 10 }}>
              <span className="anon">{result?.model_b.name ?? "Model B"}</span>
              {result?.turn.response_b && <CopyButton text={result.turn.response_b} label="B" />}
            </div>
            <div className="response">
              {result?.turn.response_b ?? <span className="spinner" />}
              {loading && <span className="caret" />}
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
