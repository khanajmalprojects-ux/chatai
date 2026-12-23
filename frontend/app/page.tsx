"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { ApiError, chat, reveal, vote } from "@/lib/api";
import type { AppConfig, ChatResult, RevealResult } from "@/lib/types";
import CopyButton from "@/components/CopyButton";
import MarkdownRenderer from "@/components/MarkdownRenderer";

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

const ARENA_TABS = [
  { slug: "text", label: "Text" },
  { slug: "code", label: "Code" },
  { slug: "webdev", label: "WebDev" },
  { slug: "vision", label: "Vision" },
  { slug: "search", label: "Search" },
  { slug: "image", label: "Image" },
];

const WINNER_LABEL: Record<string, string> = {
  a: "A is better",
  b: "B is better",
  tie: "Tie",
  both_bad: "Both bad",
};

import Link from "next/link";

export default function BattlePage() {
  const [config, setConfig] = useState<AppConfig | null>(null);
  const [arena, setArena] = useState("text");
  const [prompt, setPrompt] = useState("");
  const [status, setStatus] = useState<Status>("idle");
  const [battleActive, setBattleActive] = useState(false);
  const [battle, setBattle] = useState<ChatResult | null>(null);
  const [tokenA, setTokenA] = useState("");
  const [tokenB, setTokenB] = useState("");
  const [revealInfo, setRevealInfo] = useState<RevealResult | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [pendingVote, setPendingVote] = useState<string | null>(null);
  const [files, setFiles] = useState<PendingFile[]>([]);
  const fileInputRef = useRef<HTMLInputElement>(null);
  const abortRef = useRef<AbortController | null>(null);

  const nextBattle = useCallback(() => {
    setStatus("idle");
    setBattle(null);
    setRevealInfo(null);
    setPendingVote(null);
    setTokenA("");
    setTokenB("");
    setFiles([]);
    setError(null);
    setPrompt("");
    setBattleActive(false);
  }, []);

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

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      const target = e.target as HTMLElement;
      const typing =
        target &&
        (target.tagName === "INPUT" ||
          target.tagName === "TEXTAREA" ||
          target.tagName === "SELECT" ||
          target.isContentEditable);
      if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === "k") {
        e.preventDefault();
        const searchBtn = document.getElementById("open-history-search");
        if (searchBtn) searchBtn.click();
        return;
      }
      if (typing) return;
      if (e.key === "/") {
        e.preventDefault();
        document.getElementById("prompt")?.focus();
      } else if (e.key === "n" && status === "revealed") {
        nextBattle();
      } else if (e.key === "1" && status === "done") {
        const btns = document.querySelectorAll(".lm-vote-btn");
        if (btns[0]) (btns[0] as HTMLButtonElement).click();
      } else if (e.key === "2" && status === "done") {
        const btns = document.querySelectorAll(".lm-vote-btn");
        if (btns[1]) (btns[1] as HTMLButtonElement).click();
      } else if (e.key === "3" && status === "done") {
        const btns = document.querySelectorAll(".lm-vote-btn");
        if (btns[2]) (btns[2] as HTMLButtonElement).click();
      } else if (e.key === "4" && status === "done") {
        const btns = document.querySelectorAll(".lm-vote-btn");
        if (btns[3]) (btns[3] as HTMLButtonElement).click();
      }
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [nextBattle, status]);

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
    const body = (await res.json()) as {
      media: { id: number };
      media_all: { id: number }[];
    };
    const ids = body.media_all?.map((m) => m.id) ?? [body.media?.id].filter(Number);
    return ids.map((id, i) => ({ id, name: list[i]?.name ?? "file" }));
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
      setBattleActive(true);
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
        if (
          result.degraded ||
          !result.turn.response_a.trim() ||
          !result.turn.response_b.trim()
        ) {
          const msg =
            result.turn.error_a && result.turn.error_b
              ? "Both models failed to respond — voting is disabled for this turn."
              : result.turn.error_a
                ? `Model A failed to respond (${result.turn.error_a}) — voting is disabled for this turn.`
                : result.turn.error_b
                  ? `Model B failed to respond (${result.turn.error_b}) — voting is disabled for this turn.`
                  : "One or both responses were incomplete — voting is disabled for this turn.";
          setError(msg);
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

  const busy = status === "loading";
  const showSuggest = status === "idle" && !battle && !prompt;
  const heroVisible = !battleActive;
  const arenaTabs = ARENA_TABS.filter(
    (t) => !config?.arenas || config.arenas.some((a) => a.slug === t.slug)
  );

  return (
    <div className="lm-container">
      {heroVisible && (
        <div className="lm-hero">
          <p className="lm-hero-eyebrow">Community model arena</p>
          <h1 className="lm-hero-title">Which AI model gives the best answer?</h1>
          <p className="lm-hero-sub">
            Compare two anonymous responses, vote for the one you prefer, and help
            the community build a more useful AI leaderboard.
          </p>
          <div className="lm-hero-cards">
            <Link href="/leaderboard" className="lm-hero-card">
              <span className="lm-hero-card-icon" aria-hidden="true">🏆</span>
              <span>Explore the leaderboard</span>
            </Link>
            <Link href="/models" className="lm-hero-card">
              <span className="lm-hero-card-icon" aria-hidden="true">◈</span>
              <span>Browse models</span>
            </Link>
            <Link href="/how-it-works" className="lm-hero-card">
              <span className="lm-hero-card-icon" aria-hidden="true">ⓘ</span>
              <span>How voting works</span>
            </Link>
          </div>
        </div>
      )}

      {/* Arena tab bar */}
      {heroVisible && (
        <nav className="lm-arena-tabs" aria-label="Arena selection">
          {arenaTabs.map((t) => (
            <button
              key={t.slug}
              type="button"
              className={`lm-arena-tab ${arena === t.slug ? "active" : ""}`}
              aria-pressed={arena === t.slug}
              onClick={() => setArena(t.slug)}
              disabled={busy}
            >
              {t.label}
            </button>
          ))}
        </nav>
      )}

      {/* Composer */}
      <div className="lm-composer">
        <textarea
          id="prompt"
          className="lm-prompt"
          placeholder="Enter your prompt"
          rows={4}
          value={prompt}
          aria-label="Enter your prompt"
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
              aria-label="Attach image"
              onClick={() => fileInputRef.current?.click()}
              disabled={busy || files.length >= 4}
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
              multiple
              hidden
              onChange={onPick}
            />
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
      </div>
      <p className="lm-composer-hint">
        <span><kbd>Enter</kbd> to send</span>
        <span><kbd>Shift</kbd> + <kbd>Enter</kbd> for a new line</span>
        <span className="lm-composer-hint-blind">Model names stay hidden until you vote</span>
      </p>

      {/* Suggested prompts */}
      {showSuggest && (
        <div className="lm-suggestions">
          {SUGGESTIONS.map((s) => (
            <button key={s} type="button" className="lm-suggestion" onClick={() => startBattle(s)}>
              {s}
            </button>
          ))}
        </div>
      )}

      {error && <div className="lm-error" role="alert" aria-live="polite">{error}</div>}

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
          />
          <BattleColumn
            label="B"
            content={tokenB}
            images={battle?.turn.images_b}
            streaming={busy}
            showCopy={!busy}
            winner={revealInfo?.winner === "b"}
            revealed={revealInfo?.model_b}
          />
        </div>
      )}

      {/* Vote bar */}
      {status === "done" && battle && !battle.degraded && battle.turn.response_a.trim() !== "" && battle.turn.response_b.trim() !== "" && (
        <div className="lm-vote-bar">
          {(["a", "b", "tie", "both_bad"] as const).map((winner) => (
            <button
              key={winner}
              type="button"
              className="lm-vote-btn"
              onClick={() => submitVote(winner)}
              disabled={!!pendingVote}
              aria-label={WINNER_LABEL[winner]}
            >
              {WINNER_LABEL[winner]}
            </button>
          ))}
          {pendingVote && <span className="lm-vote-status">Recording…</span>}
        </div>
      )}
      {status === "done" && battle && (battle.degraded || !battle.turn.response_a.trim() || !battle.turn.response_b.trim()) && (
        <div className="lm-reveal-actions" style={{ marginTop: 12 }}>
          <button type="button" className="lm-next-btn" onClick={nextBattle}>
            New battle
          </button>
        </div>
      )}

      {/* Reveal */}
      {status === "revealed" && revealInfo && (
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
            <button className="lm-next-btn" onClick={nextBattle}>
              New battle
            </button>
            <span className="lm-hint">Press <kbd>n</kbd> for next battle</span>
          </div>
        </div>
      )}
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
}: {
  label: string;
  content: string;
  images?: string[];
  streaming: boolean;
  showCopy: boolean;
  winner: boolean;
  revealed?: { name?: string; provider?: string } | null;
}) {
  return (
    <div className={`lm-col ${winner ? "lm-col-winner" : ""}`}>
      <div className="lm-col-header">
        <span className="lm-col-label">{revealed?.name ?? label}</span>
        {winner && <span className="lm-winner-tag">Winner</span>}
        {showCopy && content && <CopyButton text={content} label={`${label} response`} />}
      </div>
      <div className="lm-col-body" aria-live="polite" aria-atomic="false">
        {images && images.length > 0 && (
          <div style={{ display: "flex", gap: 8, flexWrap: "wrap", marginBottom: 12 }}>
            {images.map((u) => (
              // eslint-disable-next-line @next/next/no-img-element -- URLs come from provider/API responses and are intentionally not a fixed Next image host.
              <img key={u} src={u} alt="" style={{ maxWidth: 160, borderRadius: 8, border: "1px solid var(--border)" }} />
            ))}
          </div>
        )}
        {content && !streaming && <MarkdownRenderer>{content}</MarkdownRenderer>}
        {streaming && <div className="lm-skeleton" aria-hidden="true" />}
      </div>
      {streaming && (
        <div className="lm-streaming">
          streaming<span className="lm-caret" />
        </div>
      )}
    </div>
  );
}
