"use client";

import { useState } from "react";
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
    setModels(ms);
    if (ms.length >= 2) {
      setIdA(ms[0].id);
      setIdB(ms[1].id);
    }
  };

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

  const submitVote = async (winner: string) => {
    if (!result || voted) return;
    setVoted(true);
    try {
      const res = await fetch(`/api/sandbox.php?session_id=${result.session_id}&reveal=1`);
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
    <div>
      <div className="hero">
        <p className="small muted" style={{ textTransform: "uppercase", letterSpacing: "0.08em" }}>Coding workspace</p>
        <h1>Coding Sandbox</h1>
        <p className="lead">Give a build prompt. Two agents each create a small web project in a sandbox — a virtual file tree, not your server — and you judge the better build. No external keys needed: demo agents build a sample project so the preview always works.</p>
      </div>

      <div className="card lift">
        <label className="field" htmlFor="sb-prompt">Build prompt</label>
        <textarea
          id="sb-prompt"
          className="textarea"
          rows={4}
          maxLength={4000}
          placeholder="e.g. Build a small countdown timer page with a start/stop button…"
          value={prompt}
          onChange={(e) => setPrompt(e.target.value)}
          disabled={busyAll}
        />
        <div style={{ display: "flex", gap: 12, flexWrap: "wrap", alignItems: "center", marginTop: 12 }}>
          <label className="field" style={{ margin: 0 }}>Agent A</label>
          <select className="select" aria-label="Agent A" value={idA} onChange={(e) => setIdA(Number(e.target.value))} disabled={busyAll}>
            {models.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}
          </select>
          <label className="field" style={{ margin: 0 }}>Agent B</label>
          <select className="select" aria-label="Agent B" value={idB} onChange={(e) => setIdB(Number(e.target.value))} disabled={busyAll}>
            {models.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}
          </select>
          <button className="btn btn-grad btn-glow" onClick={startBuild} disabled={busyAll}>
            {busy ? "Building…" : "Build"}
          </button>
        </div>
        <p className="small muted mt">Demo agents are selected by default. Real agents use their sandbox tools to write files.</p>
        {msg && <div className="error-banner mt">{msg}</div>}
      </div>

      {result && (
        <div className="card mt" style={{ animation: "fadeIn 0.35s var(--ease)" }}>
          <div className="grid grid-2" style={{ gridTemplateColumns: "1fr 1fr", gap: 0 }}>
            <SidePanel side="A" data={result.sides.a} />
            <SidePanel side="B" data={result.sides.b} />
          </div>

          <div style={{ borderTop: "1px solid var(--border)", padding: "14px 16px", display: "flex", gap: 10, flexWrap: "wrap", alignItems: "center" }}>
            <span className="small muted">Which build is better?</span>
            <button className="btn btn-secondary" onClick={() => submitVote("a")} disabled={voted}>A is better</button>
            <button className="btn btn-secondary" onClick={() => submitVote("tie")} disabled={voted}>It's a tie</button>
            <button className="btn btn-secondary" onClick={() => submitVote("b")} disabled={voted}>B is better</button>
          </div>

          {reveal && (
            <div className="grid grid-2" style={{ borderTop: "1px solid var(--border)", padding: "14px 16px", animation: "fadeIn 0.3s var(--ease)" }}>
              <div><span className="tiny muted">Agent A</span><div className="strong">{reveal.a.name}</div></div>
              <div><span className="tiny muted">Agent B</span><div className="strong">{reveal.b.name}</div></div>
            </div>
          )}

          <div style={{ borderTop: "1px solid var(--border)", padding: "14px 16px", display: "flex", gap: 10, flexWrap: "wrap", alignItems: "center" }}>
            <textarea className="textarea" rows={2} placeholder="Tell both agents what to change next…" value={followup} onChange={(e) => setFollowup(e.target.value)} disabled={followupBusy} style={{ flex: 1, minWidth: 220 }} />
            <button className="btn btn-secondary" onClick={rebuild} disabled={followupBusy || !followup.trim()}>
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
    <div style={{ borderRight: side === "A" ? "1px solid var(--border)" : "none", minWidth: 0 }}>
      <div style={{ padding: "12px 16px", borderBottom: "1px solid var(--border)", display: "flex", gap: 10, alignItems: "center" }}>
        <span className="anon">Side {side}</span>
        {data.synthetic && <span className="pill">Demo</span>}
        {data.error && <span className="small muted" title={data.error}>⚠</span>}
      </div>

      <div style={{ padding: "8px 16px 0", display: "flex", gap: 8 }}>
        <button className="btn btn-ghost btn-sm" onClick={() => setOpenTab("files")} style={{ opacity: openTab === "files" ? 1 : 0.6 }}>Files ({data.files.length})</button>
        <button className="btn btn-ghost btn-sm" onClick={() => setOpenTab("steps")} style={{ opacity: openTab === "steps" ? 1 : 0.6 }}>Steps ({data.steps.length})</button>
      </div>

      <div style={{ padding: "10px 16px", maxHeight: 320, overflowY: "auto" }}>
        {openTab === "files" ? (
          data.files.length === 0 ? (
            <p className="small muted">No files yet.</p>
          ) : (
            <ul style={{ listStyle: "none", padding: 0, margin: 0, display: "grid", gap: 4 }}>
              {data.files.map((f) => (
                <li key={f.path} className="small" style={{ display: "flex", justifyContent: "space-between", gap: 10 }}>
                  <code style={{ overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap" }}>{f.path}</code>
                  <span className="tiny muted">{f.size} B</span>
                </li>
              ))}
            </ul>
          )
        ) : (
          data.steps.length === 0 ? (
            <p className="small muted">No steps.</p>
          ) : (
            <ul style={{ listStyle: "none", padding: 0, margin: 0, display: "grid", gap: 6 }}>
              {data.steps.map((s, i) => (
                <li key={i} className="small" style={{ display: "flex", gap: 8, alignItems: "flex-start" }}>
                  <span style={{ color: s.ok ? "var(--ok)" : "var(--warn)" }}>{s.ok ? "✓" : "✕"}</span>
                  <div>
                    <code>{s.tool}</code>
                    {s.output && <div className="tiny muted" style={{ whiteSpace: "pre-wrap", marginTop: 2 }}>{s.output.slice(0, 300)}</div>}
                  </div>
                </li>
              ))}
            </ul>
          )
        )}
        {data.verify && (
          <div className="tiny muted" style={{ marginTop: 10, borderTop: "1px solid var(--border)", paddingTop: 8 }}>
            Auto-verify: {data.verify.ok ? <span style={{ color: "var(--ok)" }}>all files pass</span> : <span style={{ color: "var(--warn)" }}>needs attention</span>}
          </div>
        )}
      </div>

      <div style={{ borderTop: "1px solid var(--border)", padding: "10px 16px" }}>
        <iframe
          sandbox="allow-scripts"
          referrerPolicy="no-referrer"
          title={`Preview of side ${side}`}
          srcDoc={buildPreviewDoc(data.files)}
          style={{ width: "100%", height: 220, border: "1px solid var(--border)", borderRadius: 8, background: "#fff" }}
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
