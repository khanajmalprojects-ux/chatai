"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { ApiError, chat, reveal, vote } from "@/lib/api";
import type { AppConfig, ChatResult, RevealResult } from "@/lib/types";
import CopyButton from "@/components/CopyButton";

type Status = "idle" | "loading" | "done" | "voted" | "revealed";

interface PendingFile {
  id: number;
  name: string;
}

const SUGGESTIONS = [
  "Explain how the Elo rating system works in one paragraph.",
  "Write a haiku about the ocean.",
  "Give me 5 ideas for a small weekend coding project.",
  "What are three good habits for learning faster?",
];

const WINNER_LABEL: Record<string, string> = {
  a: "Model A",
  b: "Model B",
  tie: "Tie",
  both_bad: "Both bad",
};

export default function BattlePage() {
  const [config, setConfig] = useState<AppConfig | null>(null);
  const [arena, setArena] = useState("text");
  const [prompt, setPrompt] = useState("");
  const [status, setStatus] = useState<Status>("idle");
  const [battle, setBattle] = useState<ChatResult | null>(null);
  const [tokenA, setTokenA] = useState("");
  const [tokenB, setTokenB] = useState("");
  const [revealInfo, setRevealInfo] = useState<RevealResult | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [pendingVote, setPendingVote] = useState<string | null>(null);
  const [files, setFiles] = useState<PendingFile[]>([]);
  const fileInputRef = useRef<HTMLInputElement>(null);
  const abortRef = useRef<AbortController | null>(null);

  useEffect(() => {
    fetch("/api/config.php")
      .then((r) => r.json())
      .then((c) => {
        setConfig(c);
        setArena(c?.arenas?.[0]?.slug ?? "text");
      })
      .catch(() => {});
  }, []);

  useEffect(() => {
    return () => abortRef.current?.abort();
  }, []);

  // Keyboard shortcuts: "/" focuses the prompt, "n" starts a new battle.
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      const target = e.target as HTMLElement;
      if (target && (target.tagName === "INPUT" || target.tagName === "TEXTAREA" || target.tagName === "SELECT")) return;
      if (e.key === "/") {
        e.preventDefault();
        document.getElementById("prompt")?.focus();
      } else if (e.key === "n" && status === "revealed") {
        nextBattle();
      }
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [status]);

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
    return ids.map((id) => ({ id, name: list[ids.indexOf(id)]?.name ?? "file" }));
  };

  const onPick = async (e: React.ChangeEvent<HTMLInputElement>) => {
    const picked = Array.from(e.target.files ?? []);
    e.target.value = "";
    if (!picked.length) return;
    if (picked.length > 4) {
      setError("Attach at most 4 files.");
      return;
    }
    try {
      const up = await uploadFiles(picked);
      setFiles((prev) => [...prev, ...up].slice(0, 4));
      setError(null);
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Upload failed.");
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
      if (promptOverride) setPrompt(text);
      const controller = new AbortController();
      abortRef.current = controller;
      try {
        const result = await chat(
          {
            prompt: text,
            mode: "battle",
            arena,
            category: "overall",
            stream: true,
            media_ids: files.map((f) => f.id),
          },
          {
            signal: controller.signal,
            onToken: (side, t) => {
              if (side === "a") setTokenA((prev) => prev + t);
              else setTokenB((prev) => prev + t);
            },
          },
        );
        setBattle(result);
        setTokenA(result.turn.response_a);
        setTokenB(result.turn.response_b);
        if (result.degraded) {
          setError(
            result.turn.error_a || result.turn.error_b
              ? "One side failed to answer — you can still vote or start a new battle."
              : null,
          );
        }
        setStatus("done");
      } catch (e) {
        if (e instanceof DOMException && e.name === "AbortError") return;
        setError(e instanceof ApiError ? e.message : "Could not start the battle.");
        setStatus("idle");
      }
    },
    [arena, files, prompt, status],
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
    } catch (e) {
      setError(e instanceof ApiError ? e.message : "Vote failed.");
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
  const showSuggest = status === "idle" && !battle && !prompt;

  return (
    <div>
      <div className="hero">
        <h1>Battle AI models</h1>
        <p className="lead">
          Two anonymous models answer the same prompt. Compare blind, vote for the
          better answer — and move the Elo leaderboard.
        </p>
      </div>

      <div className="card lift" role="region" aria-label="Battle composer">
        <div className="grid" style={{ gridTemplateColumns: "1fr 220px" }}>
          <div>
            <label className="field" htmlFor="prompt">Prompt</label>
            <textarea
              id="prompt"
              className="textarea"
              placeholder="Ask the models anything…"
              value={prompt}
              onChange={(e) => setPrompt(e.target.value)}
              onKeyDown={(e) => {
                if (e.key === "Enter" && !e.shiftKey) {
                  e.preventDefault();
                  startBattle();
                }
              }}
              disabled={busy}
            />
            <div className="mt" style={{ display: "flex", gap: 10, alignItems: "center", flexWrap: "wrap" }}>
              <button
                type="button"
                className="btn btn-secondary btn-sm"
                onClick={() => fileInputRef.current?.click()}
                disabled={busy || files.length >= 4}
              >
                Attach file
              </button>
              {files.map((f) => (
                <span key={f.id} className="pill">
                  {f.name}
                  <button
                    type="button"
                    aria-label={`Remove ${f.name}`}
                    onClick={() => setFiles((prev) => prev.filter((x) => x.id !== f.id))}
                    style={{ background: "none", border: "none", cursor: "pointer", padding: "0 0 0 6px" }}
                  >
                    ×
                  </button>
                </span>
              ))}
              <input
                ref={fileInputRef}
                type="file"
                accept=""
                multiple
                hidden
                onChange={onPick}
              />
            </div>
          </div>
          <div>
            <label className="field" htmlFor="arena">Arena</label>
            <select
              id="arena"
              className="select"
              value={arena}
              onChange={(e) => setArena(e.target.value)}
              disabled={busy}
            >
              {(config?.arenas ?? []).map((a) => (
                <option key={a.slug} value={a.slug}>{a.label}</option>
              ))}
            </select>
          </div>
        </div>

        {showSuggest && (
          <div className="suggest">
            <span className="small muted" style={{ alignSelf: "center" }}>Try:</span>
            {SUGGESTIONS.map((s) => (
              <button key={s} className="pill" onClick={() => startBattle(s)}>
                {s}
              </button>
            ))}
          </div>
        )}

        <div className="mt" style={{ display: "flex", gap: 10, alignItems: "center" }}>
          <button className="btn btn-grad btn-glow" onClick={() => startBattle()} disabled={busy}>
            {busy ? "Battle in progress…" : "Start battle"}
          </button>
          <span className="small muted">⏎ Enter</span>
        </div>
      </div>

      {error && <div className="error-banner mt" role="alert" aria-live="polite">{error}</div>}

      {(busy || battle) && (
        <div className="battle-grid mt">
          <BattleColumn
            title="Model A"
            content={tokenA}
            streaming={busy}
            showCopy={!busy}
            winner={revealInfo?.winner === "a"}
            revealed={revealInfo?.model_a}
          />
          <BattleColumn
            title="Model B"
            content={tokenB}
            streaming={busy}
            showCopy={!busy}
            winner={revealInfo?.winner === "b"}
            revealed={revealInfo?.model_b}
          />
        </div>
      )}

      {status === "done" && battle && (
        <div className="card mt" role="region" aria-label="Vote for better answer">
          <h3 style={{ marginBottom: 12 }}>Who gave the better answer?</h3>
          <div className="vote-row">
            {(["a", "b", "tie", "both_bad"] as const).map((winner) => (
              <button
                key={winner}
                className={`vote-btn ${winner === "a" ? "accent" : ""}`}
                onClick={() => submitVote(winner)}
                disabled={!!pendingVote}
              >
                <span style={{ fontSize: 16 }}>
                  {winner === "a" ? "🏆" : winner === "b" ? "🏆" : winner === "tie" ? "⚖️" : "❌"}
                </span>
                {WINNER_LABEL[winner]}
              </button>
            ))}
          </div>
          {pendingVote && (
            <div className="muted small mt" style={{ display: "flex", gap: 8, alignItems: "center", justifyContent: "center" }}>
              <span className="spinner" /> Recording vote…
            </div>
          )}
        </div>
      )}

      {status === "revealed" && revealInfo && (
        <div className="card mt" style={{ animation: "fadeIn 0.35s var(--ease)" }} role="region" aria-label="Battle result reveal">
          <h3>Reveal</h3>
          <div className="grid grid-2">
            <RevealCard side={revealInfo.model_a} won={revealInfo.winner === "a"} />
            <RevealCard side={revealInfo.model_b} won={revealInfo.winner === "b"} />
          </div>
          <div style={{ display: "flex", gap: 10, alignItems: "center", marginTop: 16 }}>
            <button className="btn" onClick={nextBattle}>Next battle</button>
            <span className="small muted">
              Winner: {WINNER_LABEL[revealInfo.winner ?? ""] ?? revealInfo.winner}
            </span>
            <span className="small muted">Press <kbd>n</kbd> for next battle</span>
          </div>
        </div>
      )}
    </div>
  );
}

function BattleColumn({
  title,
  content,
  streaming,
  showCopy,
  winner,
  revealed,
}: {
  title: string;
  content: string;
  streaming: boolean;
  showCopy: boolean;
  winner: boolean;
  revealed?: { name?: string; provider?: string } | null;
}) {
  return (
    <div className={`card battle-col ${winner ? "winner" : ""}`}>
      <div style={{ display: "flex", alignItems: "center", justifyContent: "space-between", gap: 10 }}>
        <div style={{ display: "flex", alignItems: "center", gap: 10, flexWrap: "wrap" }}>
          <span className="anon">{revealed?.name ?? title}</span>
          {winner && <span className="pill accent">🏆 Winner</span>}
        </div>
        {showCopy && content && <CopyButton text={content} label={`${title} response`} />}
      </div>
      {revealed?.provider && <div className="small muted">{revealed.provider}</div>}
      <div className="response">
        {content || (
          streaming ? (
            <span className="skeleton" style={{ display: "block", height: 14, width: "90%" }} aria-hidden="true" />
          ) : (
            <span className="muted" aria-live="polite">Awaiting response…</span>
          )
        )}
      </div>
      {streaming && <div className="small muted" style={{ display: "flex", gap: 8, alignItems: "center" }}>streaming <span className="caret" /></div>}
    </div>
  );
}

function RevealCard({
  side,
  won,
}: {
  side: { name: string; provider: string; license?: string | null };
  won: boolean;
}) {
  return (
    <div className="card interactive" style={{ padding: "16px" }}>
      <div style={{ display: "flex", alignItems: "center", justifyContent: "space-between", gap: 10 }}>
        <strong>{side.name}</strong>
        {won && <span className="pill accent">Winner</span>}
      </div>
      <div className="small muted mt">{side.provider}</div>
      {side.license && <div className="small muted">{side.license}</div>}
    </div>
  );
}
