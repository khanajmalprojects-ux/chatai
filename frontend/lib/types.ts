// Shared types matching the PHP backend contract (api/*.php).

export interface ArenaInfo {
  slug: string;
  label: string;
  modality: string;
  description?: string;
}

export interface Category {
  slug: string;
  label: string;
  sort_order?: number;
}

export interface AppConfig {
  ok: boolean;
  arenas: ArenaInfo[];
  categories: Category[];
  presets?: { slug: string; label?: string; name?: string }[];
  limits?: {
    prompt_max?: number;
    prompt_max_by_arena?: Record<string, number>;
    [key: string]: unknown;
  };
}

export interface ModelSummary {
  id: number;
  name: string;
  is_codename?: boolean;
  provider: string;
  org?: string;
  organization?: string;
  license?: string | null;
  params?: string | null;
  context_length?: number | null;
  release_date?: string | null;
  model_type?: string;
  modalities?: string;
  supports_vision?: boolean;
  supports_search?: boolean;
  min_output_tokens?: number | null;
  input_price_per_1M?: number | null;
  output_price_per_1M?: number | null;
  elo_rating?: number;
  rating?: number;
  bt_rating?: number | null;
  total_battles?: number;
  win_rate?: number;
  active?: number;
  ready?: boolean;
}

export interface LeaderboardRow extends ModelSummary {
  rating: number;
  rating_ci_low?: number | null;
  rating_ci_high?: number | null;
  votes: number;
  win_rate: number;
  provisional?: boolean;
  rank?: number | null;
}

export interface LeaderboardResponse {
  ok: boolean;
  category: string;
  arena?: string;
  arenas: ArenaInfo[];
  categories: Category[];
  models: LeaderboardRow[];
  total_battles: number;
  total_votes: number;
  filters: {
    q: string;
    license: string;
    max_price: number | null;
    min_context: number | null;
    sort: string;
    price_known_only: boolean;
  };
  dataset?: DatasetStats;
}

export interface DatasetCategoryCount {
  label: string;
  slug: string;
  total: number;
}

export interface DatasetStats {
  battles: number;
  voted: number;
  turns: number;
  feedback: number;
  models: number;
  categories: number;
  by_category: DatasetCategoryCount[];
}

export interface ModelListResponse {
  ok: boolean;
  models: ModelSummary[];
  q?: string;
}

export interface CategoryStanding {
  category: string;
  battles: number;
  wins: number;
  losses: number;
  ties: number;
  rating: number;
}

export interface RecentBattle {
  id: number;
  opponent: string;
  outcome: "win" | "loss" | "tie" | "both_bad" | "none";
  category: string;
  voted_at?: string | null;
}

export interface ModelDetail extends ModelSummary {
  elo_rating: number;
  rating: number;
  wins: number;
  losses: number;
  ties: number;
  rank: number;
  total_models: number;
  categories: CategoryStanding[];
  recent_battles: RecentBattle[];
}

export interface ModelSide {
  response: string;
  error: string | null;
  latency_ms: number;
  images: string[];
  name?: string;
  provider?: string;
  org?: string;
  id?: number;
}

export interface ChatTurn {
  index: number;
  prompt: string;
  response_a: string;
  response_b: string;
  error_a: string | null;
  error_b: string | null;
  ms_a: number;
  ms_b: number;
  images_a: string[];
  images_b: string[];
  citations?: unknown[];
}

export interface ChatResult {
  ok: boolean;
  battle_id: number;
  mode: "battle" | "direct" | "sidebyside" | "max";
  ranked: boolean;
  category: string;
  arena: string;
  style: { temperature: number; max_tokens: number; preset: string };
  turn: ChatTurn;
  citations?: unknown[];
  prompt: string;
  model_a: ModelSide;
  model_b: ModelSide;
  substituted: boolean;
  failed: boolean;
  degraded: boolean;
  retry_after: number;
  model_a_id?: number;
  model_b_id?: number;
}

export interface ChatPayload {
  prompt: string;
  mode?: "battle" | "direct" | "sidebyside" | "max";
  arena?: string;
  category?: string;
  stream?: boolean;
  model_id?: number;
  model_a_id?: number;
  model_b_id?: number;
  battle_id?: number;
  images?: string[];
  media_ids?: number[];
  style?: { temperature?: number; preset?: string; prompt?: string };
}

export interface RevealSide {
  id: number;
  name: string;
  provider: string;
  org: string;
  organization: string;
  license?: string | null;
}

export interface RevealResult {
  ok: boolean;
  battle_id: number;
  model_a: RevealSide;
  model_b: RevealSide;
  winner?: string;
}

export interface VoteResult {
  ok: boolean;
  battle_id: number;
  winner: string;
  elo?: { model_a?: number; model_b?: number };
  reward?: number | null;
}
