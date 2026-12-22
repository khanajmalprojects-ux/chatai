"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { ApiError, chat, fetchModels } from "@/lib/api";
import type { ModelSummary } from "@/lib/types";
import CopyButton from "@/components/CopyButton";

interface ThreadSummary {
  id: number;
  title: string | null;
  message_count: number;
  last_preview: string | null;
  created_at: string;
}

interface ThreadMessage {
  id: number;
  role: string;
  content: string;
  model_label: string | null;
  created_at: string;
}

interface LiveTurn {
  side: "A" | "B";
  text: string;
}

async function apiGet<T>(path: string): Promise<T> {
  const res = await fetch(path, { cache: "no-store" });
  let data: unknown = null;
  try {
    data = await res.json();
  } catch {
    /* ignore */
  }
  if (!res.ok || typeof data !== "object" || data === null || !("ok" in data) || !data.ok) {
    const error = typeof data === "object" && data !== null && "error" in data && typeof data.error === "string"
      ? data.error
      : `Request failed (HTTP ${res.status}).`;
    throw new Error(error);
  }
  return data as T;
}

async function apiPost<T>(body: Record<string, unknown>): Promise<T> {
  const res = await fetch("/api/threads.php", {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify(body),
    cache: "no-store",
  });
  let data: unknown = null;
  try {
    data = await res.json();
  } catch {
    /* ignore */
  }
  if (!res.ok || typeof data !== "object" || data === null || !("ok" in data) || !data.ok) {
    const error = typeof data === "object" && data !== null && "error" in data && typeof data.error === "string"
      ? data.error
      : `Request failed (HTTP ${res.status}).`;
    throw new Error(error);
  }
  return data as T;
}

export default function WorkspacePage() {
  const [threads, setThreads] = useState<ThreadSummary[]>([]);
  const [currentId, setCurrentId] = useState<number | null>(null);
  const [title, setTitle] = useState("New chat");
  const [messages, setMessages] = useState<ThreadMessage[]>([]);
  const [models, setModels] = useState<ModelSummary[]>([]);
  const [modelA, setModelA] = useState<number>(0);
  const [modelB, setModelB] = useState<number>(0);
  const [prompt, setPrompt] = useState("");
  const [busy, setBusy] = useState(false);
  const [live, setLive] = useState<LiveTurn[]>([]);
  const [error, setError] = useState<string | null>(null);
  const timelineRef = useRef<HTMLDivElement>(null);

  const loadThreads = useCallback(async () => {
    try {
      const data = await apiGet<{ threads: ThreadSummary[] }>("/api/threads.php?list=1");
      setThreads(data.threads);
    } catch {
      /* keep current list */
    }
  }, []);

  useEffect(() => {
    loadThreads();
    fetchModels()
      .then((ms) => {
        const active = ms.filter((m) => m.active !== 0 && m.ready !== false);
        const chatCompatible = active.filter(
          (m) => m.model_type === "chat" || m.model_type === "router" || !m.model_type,
        );
        const pool = chatCompatible.length
          ? chatCompatible
          : active.filter((m) => m.model_type !== "agent");
        setModels(pool);
        setModelA(pool[0]?.id ?? 0);
        setModelB(pool[1]?.id ?? pool[0]?.id ?? 0);
      })
      .catch(() => {});
  }, [loadThreads]);

  useEffect(() => {
    timelineRef.current?.scrollTo({ top: timelineRef.current.scrollHeight });
  }, [messages, live]);

  const openThread = async (id: number) => {
    try {
      const data = await apiGet<{ thread: ThreadSummary; messages: ThreadMessage[] }>(
        `/api/threads.php?id=${id}`,
      );
      setCurrentId(id);
      setTitle(data.thread.title ?? "Untitled");
      setMessages(data.messages);
      setError(null);
    } catch (e) {
      setError(e instanceof Error ? e.message : "Could not open thread.");
    }
  };

  const newThread = async () => {
    try {
      const data = await apiPost<{ thread: { id: number } }>({ action: "create" });
      setCurrentId(data.thread.id);
      setTitle("New chat");
      setMessages([]);
      setError(null);
      await loadThreads();
    } catch (e) {
      setError(e instanceof Error ? e.message : "Could not create thread.");
    }
  };

  const send = async () => {
    const text = prompt.trim();
    if (busy || !text) return;
    if (!modelA || !modelB) {
      setError("Pick two models to chat with.");
      return;
    }
    setError(null);
    setBusy(true);

    let tid = currentId;
    if (!tid) {
      try {
        const data = await apiPost<{ thread: { id: number } }>({ action: "create" });
        tid = data.thread.id;
        setCurrentId(tid);
      } catch (e) {
        setError(e instanceof Error ? e.message : "Could not start a conversation.");
        setBusy(false);
        return;
      }
    }

    const userMsg: ThreadMessage = {
      id: -Date.now(),
      role: "user",
      content: text,
      model_label: null,
      created_at: new Date().toISOString(),
    };
    setMessages((prev) => [...prev, userMsg]);
    setLive([{ side: "A", text: "" }, { side: "B", text: "" }]);

    const currentTitle = title;
    if (currentTitle === "New chat") {
      const t = text.replace(/\s+/g, " ").trim().slice(0, 48);
      if (t) {
        setTitle(t);
        try {
          await apiPost<Record<string, unknown>>({ action: "title", id: tid, title: t });
        } catch {
          /* best-effort */
        }
      }
    }
    try {
      await apiPost<Record<string, unknown>>({ action: "log", id: tid, role: "user", content: text });
    } catch {
      /* best-effort */
    }

    const stream = async (modelId: number, side: "A" | "B") => {
      return chat(
        { prompt: text, mode: "direct", model_id: modelId, stream: true },
        {
          onToken: (_side, t) => {
            setLive((prev) => prev.map((l) => (l.side === side ? { ...l, text: l.text + t } : l)));
          },
        },
      );
    };

    try {
      const [ra, rb] = await Promise.all([stream(modelA, "A"), stream(modelB, "B")]);
      const aText = ra.turn.response_a ?? "";
      const bText = rb.turn.response_b ?? "";
      const aName = models.find((m) => m.id === modelA)?.name ?? "Model A";
      const bName = models.find((m) => m.id === modelB)?.name ?? "Model B";
      setMessages((prev) => [
        ...prev,
        { id: -Date.now() + 1, role: "assistant", content: aText, model_label: `${aName} (A)`, created_at: new Date().toISOString() },
        { id: -Date.now() + 2, role: "assistant", content: bText, model_label: `${bName} (B)`, created_at: new Date().toISOString() },
      ]);
      await Promise.all([
        apiPost<Record<string, unknown>>({ action: "log", id: tid, role: "assistant", content: aText, model_label: `${aName} (A)` }).catch(() => {}),
        apiPost<Record<string, unknown>>({ action: "log", id: tid, role: "assistant", content: bText, model_label: `${bName} (B)` }).catch(() => {}),
      ]);
      setPrompt("");
      await loadThreads();
    } catch (e) {
      if (!(e instanceof DOMException && e.name === "AbortError")) {
        setError(e instanceof ApiError ? e.message : "Could not send the message.");
      }
    } finally {
      setLive([]);
      setBusy(false);
    }
  };

  return (
    <div className="lm-workspace">
      <aside className="lm-threads-rail" aria-label="Saved conversations">
        <button type="button" className="lm-new-thread" onClick={newThread} disabled={busy}>
          + New thread
        </button>
        <div className="lm-thread-list">
          {threads.length === 0 ? (
            <p className="lm-muted lm-thread-empty">No saved threads yet.</p>
          ) : (
            threads.map((t) => (
              <button
                key={t.id}
                type="button"
                className={`lm-thread-item ${t.id === currentId ? "active" : ""}`}
                aria-current={t.id === currentId ? "true" : undefined}
                onClick={() => openThread(t.id)}
              >
                <strong>{t.title ?? "Untitled"}</strong>
                {t.last_preview && <span className="lm-muted">{t.last_preview}</span>}
              </button>
            ))
          )}
        </div>
      </aside>

      <section className="lm-workspace-main" aria-label="Workspace chat">
        <header className="lm-workspace-header">
          <div className="lm-workspace-title-wrap">
            <h1 className="lm-workspace-title">{title}</h1>
            <p className="lm-muted">Two models answer each message side by side. Conversations are saved automatically.</p>
          </div>
          <div className="lm-workspace-models">
            <label className="lm-workspace-model-label">
              <span className="lm-style-label">Model A</span>
              <select
                className="lm-model-select"
                value={modelA}
                onChange={(e) => setModelA(Number(e.target.value))}
                disabled={busy}
              >
                {models.map((m) => (
                  <option key={m.id} value={m.id}>{m.name}{m.provider ? ` (${m.provider})` : ""}</option>
                ))}
              </select>
            </label>
            <label className="lm-workspace-model-label">
              <span className="lm-style-label">Model B</span>
              <select
                className="lm-model-select"
                value={modelB}
                onChange={(e) => setModelB(Number(e.target.value))}
                disabled={busy}
              >
                {models.map((m) => (
                  <option key={m.id} value={m.id}>{m.name}{m.provider ? ` (${m.provider})` : ""}</option>
                ))}
              </select>
            </label>
          </div>
        </header>

        <div className="lm-timeline" ref={timelineRef}>
          {messages.length === 0 && live.length === 0 && (
            <p className="lm-muted lm-timeline-empty">
              Pick two models and ask a question. Your conversation is saved so you can return to it any time.
            </p>
          )}

          {messages.map((m) =>
            m.role === "user" ? (
              <div key={m.id} className="lm-msg lm-msg-user">{m.content}</div>
            ) : (
              <div key={m.id} className="lm-msg lm-msg-assistant">
                <div className="lm-msg-label">{m.model_label ?? "Assistant"}</div>
                <div className="lm-msg-content">{m.content}</div>
                {m.content && <CopyButton text={m.content} label="Copy response" />}
              </div>
            ),
          )}

          {live.map((l) => (
            <div key={l.side} className="lm-msg lm-msg-assistant lm-msg-streaming">
              <div className="lm-msg-label">{l.side === "A" ? "Model A" : "Model B"} · streaming</div>
              <div className="lm-msg-content">
                {l.text || <div className="lm-skeleton" aria-hidden="true" />}
              </div>
            </div>
          ))}
        </div>

        {error && <div className="lm-error" role="alert">{error}</div>}

        <form
          className="lm-ws-composer"
          onSubmit={(e) => {
            e.preventDefault();
            send();
          }}
        >
          <textarea
            className="lm-ws-prompt"
            placeholder="Ask both models something…"
            value={prompt}
            maxLength={8000}
            onChange={(e) => setPrompt(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === "Enter" && !e.shiftKey) {
                e.preventDefault();
                send();
              }
            }}
            disabled={busy}
          />
          <button type="submit" className="lm-send" disabled={busy || !prompt.trim()}>
            {busy ? "Working…" : "Send"}
          </button>
        </form>
      </section>
    </div>
  );
}
