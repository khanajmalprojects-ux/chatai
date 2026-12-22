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
    <div className="lm-container">
      <div className="lm-page-header">
        <h1 className="lm-page-title">Direct chat</h1>
        <p className="lm-page-sub">Talk to a single model, by name.</p>
      </div>

      <div className="lm-composer">
        <textarea
          id="dp"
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
          <select
            className="lm-model-select"
            value={modelId}
            aria-label="Choose a model"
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
          <button
            type="button"
            className="lm-send"
            onClick={send}
            disabled={loading}
          >
            {loading ? "…" : "Send"}
          </button>
        </div>
      </div>

      {error && <div className="lm-error" role="alert" aria-live="polite">{error}</div>}

      {(loading || content) && (
        <div className="lm-col">
          <div className="lm-col-header">
            <span className="lm-col-label">{modelName || "Model"}</span>
            {content && !loading && <CopyButton text={content} label="response" />}
          </div>
          <div className="lm-col-body">
            {content || (loading ? <div className="lm-skeleton" aria-hidden="true" /> : null)}
            {loading && content && <span className="lm-caret" />}
          </div>
        </div>
      )}
    </div>
  );
}
