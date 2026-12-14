"use client";

import { useEffect, useState } from "react";
import { ApiError, chat, fetchModels } from "@/lib/api";
import CopyButton from "@/components/CopyButton";
import type { ModelSummary } from "@/lib/types";

export default function DirectChatPage() {
  const [models, setModels] = useState<ModelSummary[]>([]);
  const [modelId, setModelId] = useState<number>(0);
  const [prompt, setPrompt] = useState("");
  const [loading, setLoading] = useState(false);
  const [content, setContent] = useState("");
  const [modelName, setModelName] = useState("");
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    fetchModels()
      .then((ms) => {
        setModels(ms);
        if (ms.length) {
          setModelId(ms[0].id);
          setModelName(ms[0].name);
        }
      })
      .catch(() => {});
  }, []);

  const send = async () => {
    if (loading || !prompt.trim() || !modelId) {
      if (!modelId) setError("No model available. Add API keys on the backend.");
      return;
    }
    setError(null);
    setLoading(true);
    setContent("");
    try {
      const result = await chat(
        { prompt, mode: "direct", model_id: modelId, arena: "text", stream: true },
        { onToken: (_side, text) => setContent((prev) => prev + text) },
      );
      setContent(result.turn.response_a);
      setModelName(result.model_a.name ?? modelName);
    } catch (e) {
      setError(e instanceof ApiError ? e.message : "Request failed.");
    } finally {
      setLoading(false);
    }
  };

  return (
    <div>
      <h1>Direct chat</h1>
      <p className="lead">Talk to a single model, by name.</p>

      <div className="card mt">
        <div style={{ display: "grid", gap: 16, gridTemplateColumns: "1fr 260px" }}>
          <div>
            <label className="field" htmlFor="dp">Prompt</label>
            <textarea
              id="dp"
              className="textarea"
              placeholder="Ask the model anything…"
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
          <div>
            <label className="field" htmlFor="dm">Model</label>
            <select
              id="dm"
              className="select"
              value={modelId}
              onChange={(e) => {
                const v = Number(e.target.value);
                setModelId(v);
                setModelName(models.find((m) => m.id === v)?.name ?? "");
              }}
              disabled={loading}
            >
              {models.map((m) => (
                <option key={m.id} value={m.id}>{m.name}</option>
              ))}
            </select>
          </div>
        </div>
        <div className="mt">
          <button className="btn btn-grad btn-glow" onClick={send} disabled={loading}>
            {loading ? "Thinking…" : "Send"}
          </button>
        </div>
      </div>

      {error && <div className="error-banner mt">{error}</div>}

      {(loading || content) && (
        <div className="card lift mt">
          <div style={{ display: "flex", alignItems: "center", justifyContent: "space-between", gap: 10 }}>
            <span className="anon">{modelName}</span>
            {content && !loading && <CopyButton text={content} label="response" />}
          </div>
          <div className="response mt">
            {content || <span className="spinner" />}
            {loading && <span className="caret" />}
          </div>
        </div>
      )}
    </div>
  );
}
