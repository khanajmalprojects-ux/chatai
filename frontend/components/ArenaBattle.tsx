"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { ApiError, chat, reveal, vote } from "@/lib/api";
import { arenaCopy } from "@/lib/arenas";
import type { AppConfig, ChatResult, RevealResult } from "@/lib/types";
import CopyButton from "@/components/CopyButton";
import { showToast } from "@/components/Toast";

type Status = "idle" | "loading" | "done" | "voted" | "revealed";

const WINNER_LABEL: Record<string, string> = {
  a: "Model A",
  b: "Model B",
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

  const maxPrompt = config?.limits?.prompt_max ?? 4000;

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
    return ids.map((id) => ({ id, name: list[ids.indexOf(id)]?.name ?? "image" }));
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
            },
          },
        );
        setBattle(result);
        setTokenA(result.turn.response_a);
        setTokenB(result.turn.response_b);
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

  return (
    <div>
      <div className="hero">
        <p className="small muted" style={{ textTransform: "uppercase", letterSpacing: "0.08em" }}>
          {copy.kicker}
        </p>
        <h1>{copy.title}</h1>
        <p className="lead">{copy.lede}</p>
      </div>

      <div className="card lift">
        <div className="grid" style={{ gridTemplateColumns: "1fr 220px" }}>
          <div>
            <label className="field" htmlFor={`p-${slug}`}>Prompt</label>
            <textarea
              id={`p-${slug}`}
              className="textarea"
              placeholder={copy.placeholder}
              value={prompt}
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
          </div>
          <div style={{ display: "flex", flexDirection: "column", gap: 12 }}>
            <div>
              <label className="field" htmlFor={`c-${slug}`}>Category</label>
              <select
                id={`c-${slug}`}
                className="select"
                value={category}
                onChange={(e) => setCategory(e.target.value)}
                disabled={busy || copy.category_locked}
              >
                {copy.category_choices.map((ch) => (
                  <option key={ch.value} value={ch.value}>{ch.label}</option>
                ))}
              </select>
            </div>
            <div>
              <label className="field" htmlFor={`t-${slug}`}>Temperature</label>
              <input
                id={`t-${slug}`}
                type="range"
                min={0}
                max={2}
                step={0.1}
                value={temperature}
                onChange={(e) => setTemperature(Number(e.target.value))}
                disabled={busy}
              />
              <div className="small muted">{temperature.toFixed(1)}</div>
            </div>
            <button
              type="button"
              className="btn btn-secondary"
              onClick={() => setStyleOpen((v) => !v)}
            >
              {styleOpen ? "Hide style" : "Style"}
            </button>
          </div>
        </div>

        {styleOpen && (
          <div className="card mt" style={{ padding: 16, background: "transparent" }}>
            <div className="grid grid-2">
              <div>
                <label className="field" htmlFor={`s-${slug}`}>Preset</label>
                <select
                  id={`s-${slug}`}
                  className="select"
                  value={preset}
                  onChange={(e) => setPreset(e.target.value)}
                >
                  {(config?.presets ?? []).map((p) => (
                    <option key={p.slug} value={p.slug}>{p.name}</option>
                  ))}
                </select>
              </div>
              <div>
                <label className="field" htmlFor={`sp-${slug}`}>Custom instruction</label>
                <input
                  id={`sp-${slug}`}
                  className="textarea"
                  style={{ minHeight: 40 }}
                  placeholder="e.g. Answer in French."
                  value={stylePrompt}
                  maxLength={600}
                  onChange={(e) => setStylePrompt(e.target.value)}
                />
              </div>
            </div>
          </div>
        )}

        {copy.accept && (
          <div className="mt" style={{ display: "flex", gap: 10, alignItems: "center", flexWrap: "wrap" }}>
            <button
              type="button"
              className="btn btn-secondary btn-sm"
              onClick={() => fileInputRef.current?.click()}
              disabled={busy || files.length >= 4}
            >
              {copy.attachment_label}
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
              accept={copy.accept}
              multiple
              hidden
              onChange={onPick}
            />
          </div>
        )}

        {status === "idle" && !prompt && (
          <div className="suggest">
            <span className="small muted" style={{ alignSelf: "center" }}>Try:</span>
            {copy.suggestions.map((s) => (
              <button key={s.title} className="pill" onClick={() => startBattle(s.prompt)}>
                {s.title}
              </button>
            ))}
          </div>
        )}

        <div className="mt" style={{ display: "flex", gap: 10, alignItems: "center", flexWrap: "wrap" }}>
          <button className="btn btn-grad btn-glow" onClick={() => startBattle()} disabled={busy}>
            {busy ? "Battle in progress…" : "Start battle"}
          </button>
          <span className="small muted">⏎ Enter</span>
          <span className="small muted" style={{ marginLeft: "auto" }}>{copy.footnote}</span>
          {copy.accept && (
            <span className="small muted" style={{ marginLeft: 8 }}>Attachments: {copy.accept}</span>
          )}
        </div>
      </div>

      {error && <div className="error-banner mt">{error}</div>}

      {(busy || battle) && (
        <div className="battle-grid mt">
          <BattleColumn
            title="Model A"
            content={tokenA}
            images={battle?.turn.images_a}
            streaming={busy}
            showCopy={!busy}
            winner={revealInfo?.winner === "a"}
            revealed={revealInfo?.model_a}
          />
          <BattleColumn
            title="Model B"
            content={tokenB}
            images={battle?.turn.images_b}
            streaming={busy}
            showCopy={!busy}
            winner={revealInfo?.winner === "b"}
            revealed={revealInfo?.model_b}
          />
        </div>
      )}

      {status === "done" && battle && (
        <div className="card mt">
          <h3 style={{ marginBottom: 12 }}>Who gave the better answer?</h3>
          <div className="vote-row">
            {(["a", "b", "tie", "both_bad"] as const).map((winner) => (
              <button
                key={winner}
                className={`vote-btn ${winner === "a" ? "accent" : ""}`}
                onClick={() => submitVote(winner)}
                disabled={!!pendingVote}
              >
                <span style={{ fontSize: 16 }}>{winner === "a" ? "🏆" : winner === "b" ? "🏆" : winner === "tie" ? "⚖️" : "❌"}</span>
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
        <div className="card mt" style={{ animation: "fadeIn 0.35s var(--ease)" }}>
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
          </div>
        </div>
      )}
    </div>
  );
}

function BattleColumn({
  title,
  content,
  images,
  streaming,
  showCopy,
  winner,
  revealed,
}: {
  title: string;
  content: string;
  images?: string[];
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
      {images && images.length > 0 && (
        <div className="mt" style={{ display: "flex", gap: 8, flexWrap: "wrap" }}>
          {images.map((u) => (
            <img key={u} src={u} alt="" style={{ maxWidth: 160, borderRadius: 8, border: "1px solid var(--border)" }} />
          ))}
        </div>
      )}
      <div className="response">
        {content || (
          streaming ? (
            <span className="skeleton" style={{ display: "block", height: 14, width: "90%" }} />
          ) : (
            <span className="muted">Awaiting response…</span>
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
