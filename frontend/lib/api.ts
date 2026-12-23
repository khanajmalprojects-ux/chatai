import type {
  AppConfig,
  ChatPayload,
  ChatResult,
  LeaderboardResponse,
  ModelDetail,
  ModelListResponse,
  ModelSummary,
  RevealResult,
  VoteResult,
} from "./types";

export class ApiError extends Error {
  status: number;
  constructor(status: number, message: string) {
    super(message);
    this.status = status;
    this.name = "ApiError";
  }
}

async function parseError(res: Response): Promise<string> {
  let message = `Request failed (${res.status})`;
  try {
    const body = await res.json();
    if (typeof body?.error === "string" && body.error) message = body.error;
    else if (typeof body?.message === "string") message = body.message;
    if (body?.retry_after !== undefined) message += " — retry shortly.";
  } catch {
    /* non-JSON body; keep default message */
  }
  return message;
}

/* ---------------- SWR cache (GET endpoints only) ---------------- */

interface CacheEntry<T> {
  data: T;
  fetchedAt: number;
  ttlMs: number;
}

const cache = new Map<string, CacheEntry<unknown>>();

function cacheGet<T>(key: string): T | null {
  const entry = cache.get(key) as CacheEntry<T> | undefined;
  if (!entry) return null;
  if (Date.now() - entry.fetchedAt > entry.ttlMs) {
    cache.delete(key);
    return null;
  }
  return entry.data;
}

function cacheSet<T>(key: string, data: T, ttlMs: number): void {
  cache.set(key, { data, fetchedAt: Date.now(), ttlMs });
}

function cacheInvalidate(key: string): void {
  cache.delete(key);
}

/* ---------------- Fetch with retry ---------------- */

async function apiFetch<T>(
  path: string,
  init?: RequestInit,
  { retries = 1, ttlMs }: { retries?: number; ttlMs?: number } = {},
): Promise<T> {
  let lastErr: unknown;
  for (let attempt = 0; attempt <= retries; attempt++) {
    try {
      const res = await fetch(path, {
        ...init,
        headers: {
          "Content-Type": "application/json",
          ...(init?.headers ?? {}),
        },
        cache: "no-store",
      });
      if (!res.ok) {
        throw new ApiError(res.status, await parseError(res));
      }
      const data = (await res.json()) as T;
      // Cache only the successful fetch result, not the retry bookkeeping.
      if (ttlMs !== undefined && init?.method !== "POST") {
        cacheSet(path, data, ttlMs);
      }
      return data;
    } catch (err) {
      lastErr = err;
      // Don't retry client errors (4xx) — they won't succeed on retry.
      if (err instanceof ApiError && err.status >= 400 && err.status < 500) {
        throw err;
      }
      if (attempt < retries) {
        await new Promise((r) => setTimeout(r, 300 * (attempt + 1)));
      }
    }
  }
  throw lastErr;
}

/* ---------------- Config ---------------- */

export function fetchConfig(): Promise<AppConfig> {
  const key = "/api/config.php";
  const cached = cacheGet<AppConfig>(key);
  if (cached) return Promise.resolve(cached);
  return apiFetch<AppConfig>(key, undefined, { retries: 2, ttlMs: 60_000 });
}

/* ---------------- Chat (streaming SSE) ---------------- */

export interface ChatStreamHandlers {
  onToken?: (side: "a" | "b", text: string) => void;
  onStatus?: (event: string, data: unknown) => void;
  signal?: AbortSignal;
}

async function consumeSSE(
  res: Response,
  handlers: ChatStreamHandlers,
): Promise<ChatResult> {
  const reader = res.body?.getReader();
  if (!reader) throw new ApiError(-1, "Response body unreadable");

  const decoder = new TextDecoder();
  let buffer = "";
  let final: ChatResult | null = null;

  const dispatch = (block: string) => {
    let event = "message";
    const dataLines: string[] = [];
    for (const line of block.split("\n")) {
      if (line.startsWith("event:")) event = line.slice(6).trim();
      else if (line.startsWith("data:")) dataLines.push(line.slice(5).trim());
    }
    if (dataLines.length === 0) return;
    const data = dataLines.join("\n");
    if (event === "token") {
      try {
        const t = JSON.parse(data) as { side: string; text: string };
        if (t.text && (t.side === "a" || t.side === "b")) {
          handlers.onToken?.(t.side, t.text);
        }
      } catch { /* ignore malformed token */ }
    } else if (event === "done" || event === "message") {
      try {
        const parsed = JSON.parse(data) as ChatResult;
        if (parsed && typeof parsed === "object" && "battle_id" in parsed) {
          final = parsed;
        }
      } catch { /* ignore */ }
    } else {
      // Granular status events: "queued", "side_status", "fallback_triggered"
      try {
        const parsed = JSON.parse(data);
        handlers.onStatus?.(event, parsed);
      } catch {
        handlers.onStatus?.(event, data);
      }
    }
  };

  for (;;) {
    const { done, value } = await reader.read();
    if (done) break;
    buffer += decoder.decode(value, { stream: true });
    let idx: number;
    while ((idx = buffer.indexOf("\n\n")) !== -1) {
      const block = buffer.slice(0, idx);
      buffer = buffer.slice(idx + 2);
      dispatch(block);
    }
  }
  buffer += decoder.decode();
  if (buffer.trim()) dispatch(buffer);

  if (final) return final;
  throw new ApiError(-1, "Stream ended without a final battle payload");
}

/**
 * Send a chat/battle request. When payload.stream is true the response is SSE;
 * otherwise it is a plain JSON body (media arenas, follow-ups, agent battles).
 */
export async function chat(
  payload: ChatPayload,
  handlers: ChatStreamHandlers = {},
): Promise<ChatResult> {
  const streaming = payload.stream !== false && payload.mode !== "sidebyside";
  const byokKey =
    typeof localStorage !== "undefined"
      ? localStorage.getItem("arena-byok-key")
      : null;
  const res = await fetch("/api/chat.php", {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      ...(byokKey ? { "X-API-Key": byokKey } : {}),
    },
    body: JSON.stringify({ ...payload, stream: streaming }),
    cache: "no-store",
    signal: handlers.signal,
  });

  if (!res.ok) {
    throw new ApiError(res.status, await parseError(res));
  }

  const contentType = res.headers.get("content-type") ?? "";
  if (contentType.includes("text/event-stream")) {
    return consumeSSE(res, handlers);
  }
  return (await res.json()) as ChatResult;
}

/* ---------------- Vote & reveal ---------------- */

export function vote(battleId: number, winner: string): Promise<VoteResult> {
  cacheInvalidate("/api/leaderboard.php");
  cacheInvalidate("/api/models.php");
  return apiFetch<VoteResult>("/api/vote.php", {
    method: "POST",
    body: JSON.stringify({ battle_id: battleId, winner }),
  });
}

export function reveal(battleId: number): Promise<RevealResult> {
  return apiFetch<RevealResult>("/api/reveal.php", {
    method: "POST",
    body: JSON.stringify({ battle_id: battleId }),
  });
}

/* ---------------- Leaderboard ---------------- */

export interface LeaderboardParams {
  category?: string;
  arena?: string;
  q?: string;
  license?: string;
  max_price?: number;
  min_context?: number;
  sort?: string;
}

export function fetchLeaderboard(
  params: LeaderboardParams = {},
): Promise<LeaderboardResponse> {
  const qs = new URLSearchParams();
  if (params.category && params.category !== "overall") qs.set("category", params.category);
  if (params.arena) qs.set("arena", params.arena);
  if (params.q) qs.set("q", params.q);
  if (params.license) qs.set("license", params.license);
  if (params.max_price !== undefined && params.max_price !== null)
    qs.set("max_price", String(params.max_price));
  if (params.min_context !== undefined && params.min_context !== null)
    qs.set("min_context", String(params.min_context));
  if (params.sort) qs.set("sort", params.sort);
  const q = qs.toString();
  const path = `/api/leaderboard.php${q ? `?${q}` : ""}`;
  const cached = cacheGet<LeaderboardResponse>(path);
  if (cached) return Promise.resolve(cached);
  return apiFetch<LeaderboardResponse>(path, undefined, { retries: 2, ttlMs: 30_000 });
}

/* ---------------- Models ---------------- */

export function listModels(params: { arena?: string; q?: string } = {}): Promise<ModelListResponse> {
  const qs = new URLSearchParams();
  if (params.q) qs.set("q", params.q);
  if (params.arena) qs.set("arena", params.arena);
  const q = qs.toString();
  const path = `/api/models.php${q ? `?${q}` : ""}`;
  const cached = cacheGet<ModelListResponse>(path);
  if (cached) return Promise.resolve(cached);
  return apiFetch<ModelListResponse>(path, undefined, { retries: 2, ttlMs: 60_000 });
}

export function getModel(id: number): Promise<ModelDetail> {
  return apiFetch<{ ok: boolean; model: ModelDetail }>(`/api/models.php?id=${id}`).then(
    (r) => r.model,
  );
}

export async function fetchModels(): Promise<ModelSummary[]> {
  const r = await listModels();
  return r.models;
}
