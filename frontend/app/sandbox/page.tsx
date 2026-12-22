"use client";

import { useEffect, useState } from "react";
import { ApiError } from "@/lib/api";
import type { ModelSummary } from "@/lib/types";

type SbFile = { path: string; size: number; content: string };
type SbStep = { step: number; tool: string; ok: boolean; args?: string; output?: string };
type SbSide = {
  files: SbFile[];
  steps: SbStep[];
  synthetic: boolean;
  answer: string;
  error?: string | null;
  verify?: { ok: boolean; summary: string };
};
type SbResult = {
  ok: boolean;
  session_id: string;
  prompt: string;
  new_session: boolean;
  sides: { a: SbSide; b: SbSide };
};
type RevealSide = { name: string };

export default function SandboxPage() {
  const [prompt, setPrompt] = useState("");
  const [models, setModels] = useState<ModelSummary[]>([]);
  const [idA, setIdA] = useState(0);
  const [idB, setIdB] = useState(0);
  const [busy, setBusy] = useState(false);
  const [result, setResult] = useState<SbResult | null>(null);
  const [followup, setFollowup] = useState("");
  const [followupBusy, setFollowupBusy] = useState(false);
  const [msg, setMsg] = useState<string | null>(null);
  const [reveal, setReveal] = useState<{ a: RevealSide; b: RevealSide } | null>(null);
  const [voted, setVoted] = useState(false);

  const initModels = (ms: ModelSummary[]) => {
    const active = ms.filter((m) => m.active !== 0 && m.ready !== false);
    const agents = active.filter((m) => m.model_type === "agent");
    const pool = agents.length >= 2 ? agents : active;
    setModels(pool);
    if (pool.length >= 2) {
      setIdA((prev) => prev || pool[0].id);
      setIdB((prev) => prev || pool[1].id);
    }
  };

  useEffect(() => {
    fetch("/api/models.php")
      .then((r) => r.json())
      .then((d) => initModels(d?.models ?? []))
      .catch(() => {});
  }, []);

  const build = async (body: object, isFollowup: boolean) => {
    setMsg(null);
    if (isFollowup) setFollowupBusy(true);
    else setBusy(true);
    try {
      const res = await fetch("/api/sandbox.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(body),
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok || !data.ok) throw new ApiError(res.status, data.error || "Build failed.");
      setResult(data as SbResult);
      setReveal(null);
      setVoted(false);
      setFollowup("");
    } catch (e) {
      setMsg(e instanceof ApiError ? e.message : "Could not run the build.");
    } finally {
      setBusy(false);
      setFollowupBusy(false);
    }
  };

  const startBuild = () => {
    const text = prompt.trim();
    if (busy || !text) {
      if (!text) setMsg("Enter a build prompt.");
      return;
    }
    if (models.length === 0) {
      fetch("/api/models.php")
        .then((r) => r.json())
        .then((d) => initModels(d?.models ?? []));
    }
    build({ prompt: text, model_a: idA || undefined, model_b: idB || undefined }, false);
  };

  const rebuild = () => {
    if (followupBusy || !result) return;
    build({ prompt: result.prompt, followup, session_id: result.session_id }, true);
  };

  const submitVote = async (winner: "a" | "tie" | "b") => {
    if (!result || voted) return;
    setVoted(true);
    setMsg(null);
    try {
      const voteRes = await fetch("/api/sandbox.php?action=vote", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ session_id: result.session_id, winner }),
      });
      const voteData = await voteRes.json().catch(() => ({}));
      if (!voteRes.ok || !voteData.ok) {
        throw new Error(voteData.error || "Could not record vote.");
      }
      const res = await fetch(`/api/sandbox.php?session_id=${encodeURIComponent(result.session_id)}&reveal=1`);
      const data = await res.json();
      if (!res.ok || !data.ok) throw new Error(data.error || "Could not reveal.");
      setReveal(data as { a: RevealSide; b: RevealSide });
    } catch (e) {
      setMsg(e instanceof Error ? e.message : "Reveal failed.");
      setVoted(false);
    }
  };

  const busyAll = busy || followupBusy;

  return (
    <div className="lm-container">
      <div className="lm-page-header">
        <span className="lm-kicker">Coding workspace</span>
        <h1 className="lm-page-title">Coding Sandbox</h1>
        <p className="lm-page-sub">
          Give a build prompt. Two agents each create a small web project in a sandbox and you judge the better build. Demo agents always work without external keys.
        </p>
      </div>

      <div className="lm-composer">
        <textarea
          id="sb-prompt"
          className="lm-prompt"
          rows={4}
          maxLength={4000}
          placeholder="e.g. Build a small countdown timer page with a start/stop button…"
          value={prompt}
          onChange={(e) => setPrompt(e.target.value)}
          onKeyDown={(e) => {
            if (e.key === "Enter" && !e.shiftKey) {
              e.preventDefault();
              startBuild();
            }
          }}
          disabled={busyAll}
        />
        <div className="lm-composer-footer">
          <div className="lm-composer-actions">
            <span className="lm-style-label">Agent A</span>
            <select className="lm-model-select" aria-label="Agent A" value={idA} onChange={(e) => setIdA(Number(e.target.value))} disabled={busyAll}>
              {models.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}
            </select>
            <span className="lm-style-label">Agent B</span>
            <select className="lm-model-select" aria-label="Agent B" value={idB} onChange={(e) => setIdB(Number(e.target.value))} disabled={busyAll}>
              {models.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}
            </select>
          </div>
          <button type="button" className="lm-send" onClick={startBuild} disabled={busyAll}>
            {busy ? "Building…" : "Build"}
          </button>
        </div>
      </div>

      <div className="lm-footnote">Demo agents are selected by default. Real agents use their sandbox tools to write files.</div>

      {msg && <div className="lm-error" role="alert">{msg}</div>}

      {result && (
        <div className="lm-sandbox-result">
          <div className="lm-battle-grid">
            <SidePanel side="A" data={result.sides.a} />
            <SidePanel side="B" data={result.sides.b} />
          </div>

          <div className="lm-vote-bar">
            <span className="lm-vote-label">Which build is better?</span>
            <button type="button" className="lm-vote-btn" onClick={() => submitVote("a")} disabled={voted}>A is better</button>
            <button type="button" className="lm-vote-btn" onClick={() => submitVote("tie")} disabled={voted}>It&apos;s a tie</button>
            <button type="button" className="lm-vote-btn" onClick={() => submitVote("b")} disabled={voted}>B is better</button>
          </div>

          {reveal && (
            <div className="lm-reveal">
              <div className="lm-reveal-card">
                <span className="lm-reveal-label">Agent A</span>
                <strong>{reveal.a.name}</strong>
              </div>
              <div className="lm-reveal-card">
                <span className="lm-reveal-label">Agent B</span>
                <strong>{reveal.b.name}</strong>
              </div>
            </div>
          )}

          <div className="lm-sandbox-followup">
            <textarea
              className="lm-followup-input"
              rows={2}
              placeholder="Tell both agents what to change next…"
              value={followup}
              onChange={(e) => setFollowup(e.target.value)}
              disabled={followupBusy}
            />
            <button type="button" className="lm-send" onClick={rebuild} disabled={followupBusy || !followup.trim()}>
              {followupBusy ? "Rebuilding…" : "Rebuild both"}
            </button>
          </div>
        </div>
      )}
    </div>
  );
}

function SidePanel({ side, data }: { side: string; data: SbSide }) {
  const [openTab, setOpenTab] = useState<"files" | "steps">("files");
  return (
    <div className={`lm-col ${side === "A" ? "lm-col-aside" : ""}`}>
      <div className="lm-col-header">
        <span className="lm-col-label">Side {side}</span>
        {data.synthetic && <span className="lm-ready-badge">Demo</span>}
        {data.error && <span className="lm-muted" title={data.error}>⚠</span>}
      </div>

      <div className="lm-sb-tabs">
        <button type="button" className={`lm-sb-tab ${openTab === "files" ? "active" : ""}`} onClick={() => setOpenTab("files")}>
          Files ({data.files.length})
        </button>
        <button type="button" className={`lm-sb-tab ${openTab === "steps" ? "active" : ""}`} onClick={() => setOpenTab("steps")}>
          Steps ({data.steps.length})
        </button>
      </div>

      <div className="lm-sb-panel">
        {openTab === "files" ? (
          data.files.length === 0 ? (
            <span className="lm-muted">No files yet.</span>
          ) : (
            <ul className="lm-sb-file-list">
              {data.files.map((f) => (
                <li key={f.path} className="lm-sb-file">
                  <code>{f.path}</code>
                  <span className="lm-muted">{f.size} B</span>
                </li>
              ))}
            </ul>
          )
        ) : (
          data.steps.length === 0 ? (
            <span className="lm-muted">No steps.</span>
          ) : (
            <ul className="lm-sb-step-list">
              {data.steps.map((s, i) => (
                <li key={i} className="lm-sb-step">
                  <span className={s.ok ? "lm-step-ok" : "lm-step-fail"}>{s.ok ? "✓" : "✕"}</span>
                  <div>
                    <code>{s.tool}</code>
                    {s.output && <div className="lm-muted lm-step-output">{s.output.slice(0, 300)}</div>}
                  </div>
                </li>
              ))}
            </ul>
          )
        )}
        {data.verify && (
          <div className="lm-sb-verify">
            Auto-verify:{" "}
            {data.verify.ok ? <span className="lm-step-ok">all files pass</span> : <span className="lm-step-fail">needs attention</span>}
          </div>
        )}
      </div>

      <div className="lm-sb-preview">
        <iframe
          sandbox="allow-scripts"
          referrerPolicy="no-referrer"
          title={`Preview of side ${side}`}
          srcDoc={buildPreviewDoc(data.files)}
        />
      </div>
    </div>
  );
}

function buildPreviewDoc(files: SbFile[]): string {
  const html = files.find((f) => f.path.endsWith(".html"));
  const js = files.find((f) => f.path.endsWith(".js"));
  const css = files.find((f) => f.path.endsWith(".css"));
  return `<!DOCTYPE html><html><head><meta charset="utf-8"><style>${css?.content ?? ""}</style></head><body>${html?.content ?? "<div style='font-family:sans-serif;padding:20px'>Preview unavailable.</div>"}<script>${js?.content ?? ""}</script></body></html>`;
}
