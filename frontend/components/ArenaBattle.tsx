"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { ApiError, chat, reveal, vote } from "@/lib/api";
import { arenaCopy } from "@/lib/arenas";
import type { AppConfig, ChatResult, RevealResult } from "@/lib/types";
import CopyButton from "@/components/CopyButton";
import { showToast } from "@/components/Toast";
import MarkdownRenderer from "@/components/MarkdownRenderer";

type Status = "idle" | "loading" | "streaming" | "done" | "voted" | "revealed" | "error";

const WINNER_LABEL: Record<string, string> = {
  a: "A is better",
  b: "B is better",
  tie: "Tie",
  both_bad: "Both bad",
};

interface PendingFile {
  id: number;
  name: string;
}

export default function ArenaBattle({ slug }: { slug: string }) {
  const copy = arenaCopy(slug);
  const [config, setConfig] = useState<AppConfig | null>(null);
  const [prompt, setPrompt] = useState("");
  const [category, setCategory] = useState(copy.category);
  const [status, setStatus] = useState<Status>("idle");
  const [battle, setBattle] = useState<ChatResult | null>(null);
  const [tokenA, setTokenA] = useState("");
  const [tokenB, setTokenB] = useState("");
  const [revealInfo, setRevealInfo] = useState<RevealResult | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [pendingVote, setPendingVote] = useState<string | null>(null);
  const [files, setFiles] = useState<PendingFile[]>([]);
  const [preset, setPreset] = useState("default");
  const [temperature, setTemperature] = useState(0.7);
  const [stylePrompt, setStylePrompt] = useState("");
  const [styleOpen, setStyleOpen] = useState(false);
  const [streamStatus, setStreamStatus] = useState<{
    a: "queued" | "streaming" | "done" | "fallback" | "error";
    b: "queued" | "streaming" | "done" | "fallback" | "error";
  }>({ a: "queued", b: "queued" });
  const [fallbackMsg, setFallbackMsg] = useState<string | null>(null);
  const [battleError, setBattleError] = useState<string | null>(null);
  const fileInputRef = useRef<HTMLInputElement>(null);
  const abortRef = useRef<AbortController | null>(null);

  useEffect(() => {
    fetch("/api/config.php")
      .then((r) => r.json())
      .then((c) => {
        setConfig(c);
        const p = c?.presets?.[0]?.slug;
        if (p) setPreset(p);
      })
      .catch(() => {});
  }, []);

  useEffect(() => {
    return () => abortRef.current?.abort();
  }, []);

  const maxPrompt = config?.limits?.prompt_max_by_arena?.[slug] ?? config?.limits?.prompt_max ?? 4000;

  const uploadFiles = async (list: File[]): Promise<PendingFile[]> => {
    const fd = new FormData();
    for (const f of list) fd.append("files", f);
    const res = await fetch("/api/upload.php", { method: "POST", body: fd });
    if (!res.ok) {
      let msg = `Upload failed (${res.status})`;
      try {
        const b = await res.json();
        if (typeof b?.error === "string") msg = b.error;
      } catch {
        /* keep default */
      }
      throw new ApiError(res.status, msg);
    }
    const body = (await res.json()) as { media: { id: number }; media_all: { id: number }[] };
    const ids = body.media_all?.map((m) => m.id) ?? [body.media?.id].filter(Number);
    return ids.map((id, i) => ({ id, name: list[i]?.name ?? "image" }));
  };

  const onPick = async (e: React.ChangeEvent<HTMLInputElement>) => {
    const picked = Array.from(e.target.files ?? []);
    e.target.value = "";
    if (!picked.length) return;
    if (picked.length > 4) {
      setError("Attach at most 4 images.");
      showToast("Attach at most 4 images.", "warning");
      return;
    }
    try {
      const up = await uploadFiles(picked);
      setFiles((prev) => [...prev, ...up].slice(0, 4));
      setError(null);
      showToast(`${up.length} image(s) attached`, "success");
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Upload failed.");
      showToast(err instanceof ApiError ? err.message : "Upload failed.", "error");
    }
  };

  const startBattle = useCallback(
    async (promptOverride?: string) => {
      const text = (promptOverride ?? prompt).trim();
      if (status === "loading") return;
      if (!text) {
        setError("Enter a prompt to start a battle.");
        return;
      }
      setError(null);
      setStatus("loading");
      setBattle(null);
      setRevealInfo(null);
      setPendingVote(null);
      setTokenA("");
      setTokenB("");
      setStreamStatus({ a: "queued", b: "queued" });
      setFallbackMsg(null);
      setBattleError(null);
      if (promptOverride) setPrompt(text);
      const controller = new AbortController();
      abortRef.current = controller;
      try {
        const result = await chat(
          {
            prompt: text,
            mode: "battle",
            arena: slug,
            category,
            stream: true,
            media_ids: files.map((f) => f.id),
            style: { temperature, preset, prompt: stylePrompt || undefined },
          },
          {
            signal: controller.signal,
            onToken: (side, t) => {
              if (side === "a") setTokenA((prev) => prev + t);
              else setTokenB((prev) => prev + t);
              setStreamStatus((prev) => ({ ...prev, [side]: "streaming" }));
            },
            onStatus: (event, data) => {
              if (event === "queued") {
                setStreamStatus({ a: "queued", b: "queued" });
              } else if (event === "side_status") {
                const d = data as { side: string; status: string };
                if (d.side === "a" || d.side === "b") {
                  setStreamStatus((prev) => ({
                    ...prev,
                    [d.side]: d.status === "streaming" ? "streaming" : "done",
                  }));
                }
              } else if (event === "fallback_triggered") {
                const d = data as { side: string; from: number; to: number };
                setFallbackMsg(
                  `Model ${d.side.toUpperCase()} timed out — switched to a fallback model.`,
                );
                setStreamStatus((prev) => ({
                  ...prev,
                  [d.side]: "fallback",
                }));
              }
            },
          },
        );
        setBattle(result);
        setTokenA(result.turn.response_a);
        setTokenB(result.turn.response_b);
        setStreamStatus({ a: "done", b: "done" });
        if (result.degraded || !result.turn.response_a.trim() || !result.turn.response_b.trim()) {
          const msg = result.turn.error_a && result.turn.error_b
            ? "Both models failed to respond — voting is disabled for this turn."
            : result.turn.error_a
              ? `Model A failed to respond (${result.turn.error_a}) — voting is disabled for this turn.`
              : result.turn.error_b
                ? `Model B failed to respond (${result.turn.error_b}) — voting is disabled for this turn.`
                : "One or both responses were incomplete — voting is disabled for this turn.";
          setError(msg);
          setBattleError(msg);
        }
        setStatus("done");
      } catch (e) {
        if (e instanceof DOMException && e.name === "AbortError") return;
        setError(e instanceof ApiError ? e.message : "Could not start the battle.");
        setStatus("idle");
        showToast(e instanceof ApiError ? e.message : "Could not start the battle.", "error");
      }
    },
    [category, files, prompt, preset, slug, status, stylePrompt, temperature],
  );

  const submitVote = async (winner: string) => {
    if (!battle || pendingVote) return;
    setPendingVote(winner);
    setError(null);
    try {
      await vote(battle.battle_id, winner);
      const rev = await reveal(battle.battle_id);
      setRevealInfo(rev);
      setStatus("revealed");
      showToast("Vote recorded", "success");
    } catch (e) {
      setError(e instanceof ApiError ? e.message : "Vote failed.");
      showToast(e instanceof ApiError ? e.message : "Vote failed.", "error");
      setPendingVote(null);
    }
  };

  const nextBattle = () => {
    setStatus("idle");
    setBattle(null);
    setRevealInfo(null);
    setPendingVote(null);
    setTokenA("");
    setTokenB("");
    setFiles([]);
    setError(null);
    setPrompt("");
  };

  const busy = status === "loading";
  const showSuggest = status === "idle" && !prompt;

  return (
    <div className="lm-container">
      {/* Arena kicker */}
      <div className="lm-page-header">
        <span className="lm-kicker">{copy.kicker}</span>
        <h1 className="lm-page-title">{copy.title}</h1>
        <p className="lm-page-sub">{copy.lede}</p>
      </div>

      {/* Composer */}
      <div className="lm-composer">
        <textarea
          id={`p-${slug}`}
          className="lm-prompt"
          placeholder={copy.placeholder}
          rows={4}
          value={prompt}
          aria-label={copy.placeholder}
          maxLength={maxPrompt}
          onChange={(e) => setPrompt(e.target.value)}
          onKeyDown={(e) => {
            if (e.key === "Enter" && !e.shiftKey) {
              e.preventDefault();
              startBattle();
            }
          }}
          disabled={busy}
        />
        <div className="lm-composer-footer">
          <div className="lm-composer-actions">
            <button
              type="button"
              className="lm-attach"
              onClick={() => fileInputRef.current?.click()}
              disabled={busy || files.length >= 4}
              title="Attach image"
            >
              📎
            </button>
            {files.map((f) => (
              <span key={f.id} className="lm-file-chip">
                {f.name}
                <button
                  type="button"
                  aria-label={`Remove ${f.name}`}
                  onClick={() => setFiles((prev) => prev.filter((x) => x.id !== f.id))}
                >
                  ×
                </button>
              </span>
            ))}
            <input
              ref={fileInputRef}
              type="file"
              accept={copy.accept}
              multiple
              hidden
              onChange={onPick}
            />
            <button
              type="button"
              className="lm-style-toggle"
              onClick={() => setStyleOpen((v) => !v)}
            >
              {styleOpen ? "Hide settings" : "Settings"}
            </button>
            <select
              className="lm-model-select"
              value={category}
              onChange={(e) => setCategory(e.target.value)}
              disabled={busy || copy.category_locked}
            >
              {copy.category_choices.map((ch) => (
                <option key={ch.value} value={ch.value}>{ch.label}</option>
              ))}
            </select>
            <div className="lm-temp-row">
              <input
                type="range"
                min={0}
                max={2}
                step={0.1}
                value={temperature}
                onChange={(e) => setTemperature(Number(e.target.value))}
                disabled={busy}
              />
              <span className="lm-temp-value">{temperature.toFixed(1)}</span>
            </div>
          </div>
          <button
            type="button"
            className="lm-send"
            onClick={() => startBattle()}
              disabled={busy || !prompt.trim()}
              aria-label={busy ? "Waiting for model responses" : "Send prompt"}
          >
            {busy ? "…" : "Send"}
          </button>
        </div>

        {styleOpen && (
          <div className="lm-style-panel">
            <div className="lm-style-row">
              <label className="lm-style-label" htmlFor={`s-${slug}`}>Preset</label>
              <select
                id={`s-${slug}`}
                className="lm-model-select"
                value={preset}
                onChange={(e) => setPreset(e.target.value)}
              >
                {(config?.presets ?? []).map((p) => (
                  <option key={p.slug} value={p.slug}>{p.label ?? p.name ?? p.slug}</option>
                ))}
              </select>
            </div>
            <div className="lm-style-row">
              <label className="lm-style-label" htmlFor={`sp-${slug}`}>Custom instruction</label>
              <input
                id={`sp-${slug}`}
                className="lm-style-input"
                placeholder="e.g. Answer in French."
                value={stylePrompt}
                maxLength={600}
                onChange={(e) => setStylePrompt(e.target.value)}
              />
            </div>
          </div>
        )}
      </div>
      <p className="lm-composer-hint">
        <span><kbd>Enter</kbd> to send</span>
        <span><kbd>Shift</kbd> + <kbd>Enter</kbd> for a new line</span>
        <span className="lm-composer-hint-blind">Vote before model names are revealed</span>
      </p>

      {/* Suggestions */}
      {showSuggest && (
        <div className="lm-suggestions">
          {copy.suggestions.map((s) => (
            <button key={s.title} type="button" className="lm-suggestion" onClick={() => startBattle(s.prompt)}>
              {s.title}
            </button>
          ))}
        </div>
      )}

      {error && <div className="lm-error" role="alert" aria-live="polite">{error}</div>}

      {battleError && (
        <div className="lm-error" role="alert" aria-live="polite">
          {battleError}
          <div className="lm-error-actions" style={{ marginTop: 8 }}>
            <button
              type="button"
              className="lm-send"
              onClick={() => startBattle()}
              disabled={status === "loading"}
            >
              Retry battle
            </button>
            <button
              type="button"
              className="lm-next-btn"
              onClick={() => nextBattle()}
            >
              New battle
            </button>
          </div>
        </div>
      )}

      {/* Battle grid */}
      {(busy || battle) && (
        <div className="lm-battle-grid">
          <BattleColumn
            label="A"
            content={tokenA}
            images={battle?.turn.images_a}
            streaming={busy}
            showCopy={!busy}
            winner={revealInfo?.winner === "a"}
            revealed={revealInfo?.model_a}
            streamStatus={streamStatus.a}
            fallbackMsg={fallbackMsg}
          />
          <BattleColumn
            label="B"
            content={tokenB}
            images={battle?.turn.images_b}
            streaming={busy}
            showCopy={!busy}
            winner={revealInfo?.winner === "b"}
            revealed={revealInfo?.model_b}
            streamStatus={streamStatus.b}
            fallbackMsg={fallbackMsg}
          />
        </div>
      )}

      {/* Vote bar */}
      {status === "done" && battle && !battle.degraded && battle.turn.response_a.trim() !== "" && battle.turn.response_b.trim() !== "" && (
        <div className="lm-vote-bar" role="radiogroup" aria-label="Vote for the better model">
          {(["a", "b", "tie", "both_bad"] as const).map((winner) => (
            <button
              key={winner}
              type="button"
              className="lm-vote-btn"
              role="radio"
              aria-checked={pendingVote === winner ? "true" : "false"}
              onClick={() => submitVote(winner)}
              disabled={!!pendingVote}
              aria-label={WINNER_LABEL[winner]}
            >
              {WINNER_LABEL[winner]}
            </button>
          ))}
          {pendingVote && <span className="lm-vote-status" role="status" aria-live="polite">Recording…</span>}
        </div>
      )}
      {status === "done" && battle && (battle.degraded || !battle.turn.response_a.trim() || !battle.turn.response_b.trim()) && (
        <div className="lm-reveal-actions" style={{ marginTop: 12 }}>
          <button type="button" className="lm-next-btn" onClick={nextBattle}>New battle</button>
        </div>
      )}

      {/* Reveal */}
      {status === "revealed" && revealInfo && battle && (
        <div className="lm-reveal">
          <div className="lm-reveal-card">
            <span className="lm-reveal-label">Model A</span>
            <strong>{revealInfo.model_a?.name}</strong>
            <span className="lm-reveal-provider">{revealInfo.model_a?.provider}</span>
            {revealInfo.winner === "a" && <span className="lm-winner-tag">Winner</span>}
          </div>
          <div className="lm-reveal-card">
            <span className="lm-reveal-label">Model B</span>
            <strong>{revealInfo.model_b?.name}</strong>
            <span className="lm-reveal-provider">{revealInfo.model_b?.provider}</span>
            {revealInfo.winner === "b" && <span className="lm-winner-tag">Winner</span>}
          </div>
          <div className="lm-reveal-actions">
            <button className="lm-next-btn" onClick={nextBattle}>New battle</button>
            <a
              className="lm-next-btn"
              href={`/battle?id=${battle.battle_id}`}
              target="_blank"
              rel="noopener noreferrer"
            >
              Share
            </a>
            <button
              className="lm-next-btn"
              onClick={() => {
                if (typeof window !== "undefined") {
                  navigator.clipboard.writeText(window.location.origin + `/battle?id=${battle.battle_id}`);
                  showToast("Battle link copied", "success");
                }
              }}
            >
              Copy link
            </button>
            <span className="lm-hint">Press <kbd>n</kbd> for next battle</span>
          </div>
        </div>
      )}

      <div className="lm-footnote">{copy.footnote}</div>
    </div>
  );
}

function BattleColumn({
  label,
  content,
  images,
  streaming,
  showCopy,
  winner,
  revealed,
  streamStatus,
  fallbackMsg,
}: {
  label: string;
  content: string;
  images?: string[];
  streaming: boolean;
  showCopy: boolean;
  winner: boolean;
  revealed?: { name?: string; provider?: string } | null;
  streamStatus: "queued" | "streaming" | "done" | "fallback" | "error";
  fallbackMsg?: string | null;
}) {
  const statusLabel: Record<string, string> = {
    queued: "Waiting for model…",
    streaming: "Streaming…",
    done: "",
    fallback: "Fallback model active",
    error: "Error",
  };

  return (
    <div className={`lm-col ${winner ? "lm-col-winner" : ""}`}>
      <div className="lm-col-header">
        <span className="lm-col-label">{revealed?.name ?? label}</span>
        {winner && <span className="lm-winner-tag">Winner</span>}
        {showCopy && content && <CopyButton text={content} label={`${label} response`} />}
      </div>
      <div className="lm-col-body" aria-live="polite" aria-atomic="false" aria-label={`Model ${label} response`}>
        {images && images.length > 0 && (
          <div style={{ display: "flex", gap: 8, flexWrap: "wrap", marginBottom: 12 }}>
            {images.map((u) => (
              // eslint-disable-next-line @next/next/no-img-element -- URLs come from provider/API responses and are intentionally not a fixed Next image host.
              <img key={u} src={u} alt="" style={{ maxWidth: 160, borderRadius: 8, border: "1px solid var(--border)" }} />
            ))}
          </div>
        )}
        {content || (
          streaming ? (
            <>
              <div className="lm-skeleton" aria-hidden="true" />
              <div className="lm-streaming-status">
                {streamStatus === "fallback" && (
                  <>
                    <span className="lm-fallback-badge">⚠ Fallback model</span>
                    {fallbackMsg && <span className="lm-muted">{fallbackMsg}</span>}
                  </>
                )}
                {streamStatus === "queued" && <span className="lm-muted">Waiting for model…</span>}
                {streamStatus === "streaming" && <span className="lm-muted">Streaming…</span>}
              </div>
            </>
          ) : (
            <MarkdownRenderer>{content}</MarkdownRenderer>
          )
        )}
      </div>
      {streaming && (
        <div className="lm-streaming">
          {statusLabel[streamStatus] ?? "streaming"}<span className="lm-caret" />
        </div>
      )}
    </div>
  );
}
