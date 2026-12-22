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
  a: "A is better",
  b: "B is better",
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
    <div className="lm-container">
      <div className="lm-page-header">
        <span className="lm-kicker">Agent Arena</span>
        <h1 className="lm-page-title">Agent Arena</h1>
        <p className="lm-page-sub">
          Two autonomous agents work the same goal blind side-by-side, each free to use tools — web search, URL fetch, calculator, datetime. Pick the better agent; the winner climbs the leaderboard.
        </p>
      </div>

      <div className="lm-composer">
        <textarea
          id="agent-prompt"
          className="lm-prompt"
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
        <div className="lm-composer-footer">
          <div className="lm-composer-actions">
            <select
              className="lm-model-select"
              aria-label="Category"
              value={category}
              onChange={(e) => setCategory(e.target.value)}
              disabled={busy}
            >
              <option value="overall">Overall</option>
              <option value="coding">Coding</option>
              <option value="math">Math</option>
              <option value="reasoning">Reasoning</option>
            </select>
          </div>
          <button type="button" className="lm-send" onClick={() => startBattle()} disabled={busy}>
            {busy ? "Agents at work…" : "Start battle"}
          </button>
        </div>
      </div>

      {status === "idle" && !prompt && (
        <div className="lm-suggestions">
          {SUGGESTIONS.map((s) => (
            <button key={s.title} type="button" className="lm-suggestion" onClick={() => startBattle(s.prompt)}>
              {s.title}
            </button>
          ))}
        </div>
      )}

      {error && <div className="lm-error" role="alert" aria-live="polite">{error}</div>}

      {(busy || battle) && (
        <div className="lm-battle-grid">
          <AgentColumn
            label="Agent A"
            content={battle?.turn.response_a}
            steps={battle?.turn.steps_a}
            streaming={busy}
            winner={revealInfo?.winner === "a"}
            revealed={revealInfo?.model_a}
          />
          <AgentColumn
            label="Agent B"
            content={battle?.turn.response_b}
            steps={battle?.turn.steps_b}
            streaming={busy}
            winner={revealInfo?.winner === "b"}
            revealed={revealInfo?.model_b}
          />
        </div>
      )}

      {status === "done" && battle && (
        <div className="lm-vote-bar">
          <span className="lm-vote-label">Which agent did the better job?</span>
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

      {status === "revealed" && revealInfo && (
        <div className="lm-reveal">
          <div className="lm-reveal-card">
            <span className="lm-reveal-label">Agent A</span>
            <strong>{revealInfo.model_a?.name}</strong>
            <span className="lm-reveal-provider">{revealInfo.model_a?.provider}</span>
            {revealInfo.winner === "a" && <span className="lm-winner-tag">Winner</span>}
          </div>
          <div className="lm-reveal-card">
            <span className="lm-reveal-label">Agent B</span>
            <strong>{revealInfo.model_b?.name}</strong>
            <span className="lm-reveal-provider">{revealInfo.model_b?.provider}</span>
            {revealInfo.winner === "b" && <span className="lm-winner-tag">Winner</span>}
          </div>
          <div className="lm-reveal-actions">
            <button className="lm-next-btn" onClick={nextBattle}>New battle</button>
            <span className="lm-hint">Winner: {WINNER_LABEL[revealInfo.winner ?? ""] ?? revealInfo.winner}</span>
          </div>
        </div>
      )}
    </div>
  );
}

function AgentColumn({
  label,
  content,
  steps,
  streaming,
  winner,
  revealed,
}: {
  label: string;
  content?: string;
  steps?: Step[];
  streaming: boolean;
  winner: boolean;
  revealed?: { name?: string; provider?: string } | null;
}) {
  return (
    <div className={`lm-col ${winner ? "lm-col-winner" : ""}`}>
      <div className="lm-col-header">
        <span className="lm-col-label">{revealed?.name ?? label}</span>
        {winner && <span className="lm-winner-tag">Winner</span>}
      </div>
      {revealed?.provider && <div className="lm-muted">{revealed.provider}</div>}

      {!!steps && steps.length > 0 && (
        <div className="lm-agent-steps">
          <div className="lm-agent-steps-label">Tool steps</div>
          {steps.map((s, i) => (
            <div key={i} className="lm-agent-step">
              <span className={s.ok ? "lm-step-ok" : "lm-step-fail"}>{s.ok ? "✓" : "✕"}</span>
              <code>{s.tool}</code>
              <span className="lm-muted">step {s.step}</span>
            </div>
          ))}
        </div>
      )}

      <div className="lm-col-body">
        {content || (
          streaming ? (
            <div className="lm-skeleton" aria-hidden="true" />
          ) : (
            <span className="lm-muted">Awaiting response…</span>
          )
        )}
      </div>
      {streaming && (
        <div className="lm-streaming">
          streaming<span className="lm-caret" />
        </div>
      )}
    </div>
  );
}
