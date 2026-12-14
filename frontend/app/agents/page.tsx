"use client";

import { useState } from "react";
import { ApiError, reveal, vote } from "@/lib/api";
import type { RevealResult } from "@/lib/types";

type Step = { step: number; tool: string; ok: boolean; output?: string };
type AgentBattleResult = {
  ok: boolean;
  battle_id: number;
  ranked: boolean;
  arena: string;
  category: string;
  failed: boolean;
  degraded: boolean;
  turn: {
    prompt: string;
    response_a: string;
    response_b: string;
    error_a?: string | null;
    error_b?: string | null;
    steps_a: Step[];
    steps_b: Step[];
  };
};

const WINNER_LABEL: Record<string, string> = {
  a: "Agent A",
  b: "Agent B",
  tie: "Tie",
  both_bad: "Both bad",
};

const SUGGESTIONS = [
  { title: "Plan a migration", prompt: "Plan a step-by-step migration of a Python Flask app to Node.js, including risks and rollback." },
  { title: "Debug a bug", prompt: "A login form returns 500 on submit after a recent refactor. Walk through how you would debug it." },
  { title: "Research compare", prompt: "Compare PostgreSQL vs SQLite for a small self-hosted app with about 10k rows." },
];

export default function AgentsPage() {
  const [prompt, setPrompt] = useState("");
  const [category, setCategory] = useState("overall");
  const [status, setStatus] = useState<"idle" | "loading" | "done" | "voted" | "revealed">("idle");
  const [battle, setBattle] = useState<AgentBattleResult | null>(null);
  const [revealInfo, setRevealInfo] = useState<RevealResult | null>(null);
  const [pendingVote, setPendingVote] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  const startBattle = async (promptOverride?: string) => {
    const text = (promptOverride ?? prompt).trim();
    if (status === "loading") return;
    if (!text) {
      setError("Enter a goal to start an agent battle.");
      return;
    }
    setError(null);
    setStatus("loading");
    setBattle(null);
    setRevealInfo(null);
    setPendingVote(null);
    if (promptOverride) setPrompt(text);
    try {
      const res = await fetch("/api/agent_battle.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ prompt: text, category }),
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok || !data.ok) {
        throw new ApiError(res.status, data.error || "Agent battle failed.");
      }
      setBattle(data as AgentBattleResult);
      setStatus("done");
    } catch (e) {
      setError(e instanceof ApiError ? e.message : "Could not start the agent battle.");
      setStatus("idle");
    }
  };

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
    setError(null);
    setPrompt("");
  };

  const busy = status === "loading";

  return (
    <div>
      <div className="hero">
        <p className="small muted" style={{ textTransform: "uppercase", letterSpacing: "0.08em" }}>Agent Arena</p>
        <h1>Agent Arena</h1>
        <p className="lead">Two autonomous agents work the same goal, blind side-by-side, each free to use tools — web search, URL fetch, calculator, datetime. Pick the better agent; the winner climbs the Agent Arena leaderboard.</p>
      </div>

      <div className="card lift">
        <label className="field" htmlFor="agent-prompt">Goal</label>
        <textarea
          id="agent-prompt"
          className="textarea"
          rows={4}
          placeholder="Enter a goal for both agents to work on…"
          value={prompt}
          maxLength={4000}
          onChange={(e) => setPrompt(e.target.value)}
          onKeyDown={(e) => {
            if (e.key === "Enter" && !e.shiftKey) {
              e.preventDefault();
              startBattle();
            }
          }}
          disabled={busy}
        />
        <div style={{ display: "flex", gap: 12, alignItems: "center", flexWrap: "wrap", marginTop: 12 }}>
          <label className="field" htmlFor="agent-cat" style={{ margin: 0 }}>Category</label>
          <select id="agent-cat" className="select" value={category} onChange={(e) => setCategory(e.target.value)} disabled={busy}>
            <option value="overall">Overall</option>
            <option value="coding">Coding</option>
            <option value="math">Math</option>
            <option value="reasoning">Reasoning</option>
          </select>
          <button className="btn btn-grad btn-glow" onClick={() => startBattle()} disabled={busy}>
            {busy ? "Agents at work…" : "Start agent battle"}
          </button>
          <span className="small muted">⏎ Enter</span>
        </div>

        {status === "idle" && !prompt && (
          <div className="suggest" style={{ marginTop: 12 }}>
            <span className="small muted" style={{ alignSelf: "center" }}>Try:</span>
            {SUGGESTIONS.map((s) => (
              <button key={s.title} className="pill" onClick={() => startBattle(s.prompt)}>{s.title}</button>
            ))}
          </div>
        )}
      </div>

      {error && <div className="error-banner mt">{error}</div>}

      {(busy || battle) && (
        <div className="battle-grid mt">
          <AgentColumn title="Agent A" content={battle?.turn.response_a} steps={battle?.turn.steps_a} streaming={busy} winner={revealInfo?.winner === "a"} revealed={revealInfo?.model_a} />
          <AgentColumn title="Agent B" content={battle?.turn.response_b} steps={battle?.turn.steps_b} streaming={busy} winner={revealInfo?.winner === "b"} revealed={revealInfo?.model_b} />
        </div>
      )}

      {status === "done" && battle && (
        <div className="card mt">
          <div className="small muted mb">Which agent did the better job?</div>
          <div className="vote-row">
            {(["a", "b", "tie", "both_bad"] as const).map((winner) => (
              <button key={winner} className="btn btn-secondary" onClick={() => submitVote(winner)} disabled={!!pendingVote}>
                {WINNER_LABEL[winner]}
              </button>
            ))}
          </div>
          {pendingVote && (
            <div className="muted small mt" style={{ display: "flex", gap: 8, alignItems: "center" }}>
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
            <span className="small muted">Winner: {WINNER_LABEL[revealInfo.winner ?? ""] ?? revealInfo.winner}</span>
          </div>
        </div>
      )}
    </div>
  );
}

function AgentColumn({
  title,
  content,
  steps,
  streaming,
  winner,
  revealed,
}: {
  title: string;
  content?: string;
  steps?: Step[];
  streaming: boolean;
  winner: boolean;
  revealed?: { name?: string; provider?: string } | null;
}) {
  return (
    <div className="card battle-col">
      <div style={{ display: "flex", alignItems: "center", justifyContent: "space-between", gap: 10 }}>
        <div style={{ display: "flex", alignItems: "center", gap: 10, flexWrap: "wrap" }}>
          <span className="anon">{revealed?.name ?? title}</span>
          {winner && <span className="pill accent">Winner</span>}
        </div>
      </div>
      {revealed?.provider && <div className="small muted">{revealed.provider}</div>}

      {!!steps && steps.length > 0 && (
        <div className="mt" style={{ display: "flex", flexDirection: "column", gap: 4 }}>
          <div className="tiny muted" style={{ textTransform: "uppercase", letterSpacing: "0.05em" }}>Tool steps</div>
          {steps.map((s, i) => (
            <div key={i} className="small" style={{ display: "flex", gap: 8, alignItems: "center" }}>
              <span style={{ color: s.ok ? "var(--ok)" : "var(--warn)" }}>{s.ok ? "✓" : "✕"}</span>
              <code>{s.tool}</code>
              <span className="tiny muted">step {s.step}</span>
            </div>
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

function RevealCard({ side, won }: { side: { name: string; provider: string; license?: string | null }; won: boolean }) {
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
