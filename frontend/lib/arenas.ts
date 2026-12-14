// Per-arena copy, starter prompts, and capability flags. Ported from
// includes/battle-page.php (arena_copy). Adding an arena means a registry
// entry plus (optionally) a copy override — not a new page template.

export interface Suggestion {
  icon: string;
  tone: string;
  title: string;
  sub: string;
  prompt: string;
}

export interface CategoryChoice {
  value: string;
  label: string;
}

export interface ArenaCopy {
  kicker: string;
  title: string;
  lede: string;
  placeholder: string;
  category: string;
  category_locked: boolean;
  accept: string;
  attachment_label: string;
  footnote: string;
  suggestions: Suggestion[];
  category_choices: CategoryChoice[];
}

const ALL_CATEGORIES: CategoryChoice[] = [
  { value: "overall", label: "Auto" },
  { value: "coding", label: "Coding" },
  { value: "math", label: "Math" },
  { value: "reasoning", label: "Reasoning" },
  { value: "knowledge", label: "Knowledge" },
  { value: "creative", label: "Creative writing" },
  { value: "hard", label: "Hard prompts" },
  { value: "long_context", label: "Long context" },
  { value: "multilingual", label: "Multilingual" },
];

const DEFAULT_COPY: Omit<ArenaCopy, "suggestions" | "category_choices"> = {
  kicker: "Text arena",
  title: "Ask anything",
  lede: "Ask anything. Compare two anonymous models. Your vote shapes the open-source leaderboard.",
  placeholder: "Ask two models the same question…",
  category: "overall",
  category_locked: false,
  accept: "",
  attachment_label: "",
  footnote:
    "Your vote matters. Responses are processed by configured third-party model providers and may be inaccurate.",
};

const COPY: Record<string, Partial<ArenaCopy>> = {
  code: {
    kicker: "Code arena",
    title: "Ship better code",
    lede: "Describe a function, a bug, or a refactor. Two anonymous models write it; you pick the one that actually runs.",
    placeholder: "Describe the code you want, or paste a snippet to fix…",
    category: "coding",
    category_locked: true,
    footnote: "Judge the code, not the explanation. Votes here feed the separate Code leaderboard.",
  },
  webdev: {
    kicker: "WebDev arena",
    title: "Build a working interface",
    lede: "Describe a page or mini app. Two models produce self-contained HTML, CSS and JavaScript for you to compare.",
    placeholder: "Describe the interface you want to build…",
    category: "coding",
    category_locked: true,
    footnote: "Ask for a single self-contained file so the results are directly comparable.",
  },
  vision: {
    kicker: "Vision arena",
    title: "Ask about a picture",
    lede: "Attach an image and question it. Two anonymous vision models answer from the same picture.",
    placeholder: "Attach an image, then ask a question about it…",
    accept: "image/png,image/jpeg,image/webp,image/gif",
    attachment_label: "Attach image",
    footnote:
      "Images are sent to whichever vision provider is answering. Do not attach anything sensitive.",
  },
  search: {
    kicker: "Search arena",
    title: "Answer, then prove it",
    lede: "Both models answer your question from the same live web results, with sources you can open.",
    placeholder: "Ask something that needs current facts…",
    category: "knowledge",
    footnote: "Both sides see identical search results, so citations are directly comparable.",
  },
  image: {
    kicker: "Text-to-Image",
    title: "Describe a picture",
    lede: "Write an image prompt. Two generators produce a picture each; judge composition, detail and prompt fidelity.",
    placeholder: "Describe the image you want…",
    category: "creative",
    footnote:
      "Without a media provider key this arena uses local placeholders so the flow still works.",
  },
  "image-edit": {
    kicker: "Image Edit",
    title: "Attach and change something",
    lede: "Attach one or more images and describe the edit. Two models return an edited version each.",
    placeholder: "Attach an image, then describe the change…",
    category: "creative",
    accept: "image/png,image/jpeg,image/webp",
    attachment_label: "Attach image",
    footnote:
      "Without a media provider key this arena uses local placeholders so the flow still works.",
  },
  video: {
    kicker: "Text-to-Video",
    title: "Describe a shot",
    lede: "Write a shot description, or attach a frame to animate. Two models return a clip each.",
    placeholder: "Describe the video shot you want…",
    category: "creative",
    accept: "image/png,image/jpeg,image/webp",
    attachment_label: "Attach first frame",
    footnote:
      "Without a media provider key this arena uses local placeholders so the flow still works.",
  },
  audio: {
    kicker: "Audio arena",
    title: "Ask about a sound",
    lede: "Attach an audio clip and question it. Two anonymous models answer from the same sound.",
    placeholder: "Attach an audio file, then ask a question about it…",
    accept: "audio/mpeg,audio/mp3,audio/wav",
    attachment_label: "Attach audio",
    footnote:
      "Audio files are sent to whichever provider is answering. Do not attach anything sensitive.",
  },
  copilot: {
    kicker: "Copilot arena",
    title: "Finish the line",
    lede: "Give a short prompt or a partial snippet. Two models continue it as an inline coding assistant would.",
    placeholder: "Start a function, a comment, or a docstring and let both models continue it…",
    category: "coding",
    category_locked: true,
    footnote: "Keep it short. This arena scores completion quality, not explanation.",
  },
  document: {
    kicker: "Document arena",
    title: "Ask about a long document",
    lede: "Paste a long passage, then question it. Two models answer from the same text so retrieval quality is comparable.",
    placeholder: "Paste the document, then ask your question…",
    category: "long_context",
    category_locked: true,
    accept: "application/pdf,text/plain,text/markdown,.docx,.csv",
    attachment_label: "Attach document",
    footnote:
      "Vote on retrieval and grounding, not writing style. This arena accepts up to 60,000 characters.",
  },
  agents: {
    kicker: "Agent arena",
    title: "Watch agents work",
    lede: "Give a goal. Two autonomous agents work it with tools — search, fetching, math — then answer. You judge the better agent.",
    placeholder: "Give the agents a multi-step goal to work on…",
    footnote:
      "Each agent may use up-to-date web search to answer. Responses are processed by configured third-party providers and may be inaccurate.",
  },
};

const SUGGESTIONS: Record<string, Suggestion[]> = {
  text: [
    { icon: "sparkles", tone: "lavender", title: "Explain simply", sub: "Make a complex idea approachable", prompt: "Explain why the sky appears blue using an analogy a ten-year-old would enjoy." },
    { icon: "code", tone: "blue", title: "Build something", sub: "Solve a practical coding problem", prompt: "Write a Python function that efficiently groups anagrams while preserving the original word order. Include tests and briefly explain the time complexity." },
    { icon: "pen", tone: "peach", title: "Start a story", sub: "Explore an unusual premise", prompt: "Give me three thoughtful opening paragraphs for a short story about a city where memories are traded like currency." },
    { icon: "bug", tone: "green", title: "Review some code", sub: "Find errors and improve the result", prompt: "Find the bug in this SQL query and explain the fix: SELECT users.name, COUNT(orders.id) FROM users JOIN orders ON users.email = orders.customer GROUP BY users.name ORDER BY COUNT DESC LIMIT 10;" },
  ],
  code: [
    { icon: "code", tone: "blue", title: "Fix a race condition", sub: "Concurrency debugging", prompt: "This Go code drops messages under load. Find the race, explain it, and show the fix:\n\nfunc (w *Worker) Handle(ctx context.Context, m Msg) {\n    go func() { w.results <- m.Result }()\n    select {\n    case w.results <- m.Result:\n    default:\n    }\n}" },
    { icon: "bug", tone: "green", title: "Explain a crash", sub: "Read a stack trace", prompt: "Explain what causes this error and how to fix it properly:\n\nTypeError: Cannot read properties of null (reading 'map')\n    at renderChart (chart.js:142:31)\n    at updateDashboard (app.js:88:12)" },
    { icon: "code", tone: "lavender", title: "Write a CLI", sub: "Argument parsing to exit code", prompt: "Write a Rust CLI that takes `--input <path>`, `--format json|csv`, and `--dry-run`. Validate input, handle missing files gracefully, and return meaningful exit codes." },
    { icon: "code", tone: "peach", title: "Refactor for tests", sub: "Make it unit-testable", prompt: "Refactor this so it can be unit-tested without touching the network or the filesystem. Keep the public API identical and show the tests.\n\nclass PriceClient {\n  async get(url) { const r = await fetch(url); return (await r.json()).price; }\n}" },
  ],
  webdev: [
    { icon: "columns", tone: "lavender", title: "Pricing table", sub: "Three tiers, responsive", prompt: "Build a single self-contained HTML file with a three-tier pricing table. Include a monthly/annual toggle that animates, and make it fully responsive down to 360px." },
    { icon: "columns", tone: "blue", title: "Kanban board", sub: "Drag and drop columns", prompt: "Build a self-contained HTML kanban board with drag-and-drop cards across four columns, add-card buttons, and localStorage persistence. No external libraries." },
    { icon: "code", tone: "green", title: "Markdown preview", sub: "Two-pane live editor", prompt: "Build a self-contained two-pane markdown editor with live preview. No external libraries - write the parser yourself. Include a debounce and a word count." },
    { icon: "sparkles", tone: "peach", title: "Loading skeleton", sub: "Shimmer and states", prompt: "Build a self-contained component that shows a shimmering loading skeleton, then swaps to a success state with a retry button on failure. Include empty and error states." },
  ],
  vision: [
    { icon: "sparkles", tone: "lavender", title: "What is in this photo?", sub: "Basic scene description", prompt: "Describe everything visible in this image, including any text you can read." },
    { icon: "code", tone: "blue", title: "Transcribe this", sub: "Read the exact text", prompt: "Transcribe all text in this image exactly as it appears, preserving line breaks and layout." },
    { icon: "bug", tone: "green", title: "What is wrong here?", sub: "Spot the error in a screenshot", prompt: "This is a screenshot of an error. Identify what is wrong and give the specific fix." },
    { icon: "pen", tone: "peach", title: "Write a caption", sub: "Alt text and social copy", prompt: "Write a concise alt text for this image, then three distinct social captions of different tones." },
  ],
  search: [
    { icon: "search", tone: "lavender", title: "Today's news", sub: "Needs live sources", prompt: "What are the most significant technology news stories in the past 24 hours? Cite your sources." },
    { icon: "chart", tone: "blue", title: "Current numbers", sub: "Look up a statistic", prompt: "What is the current global population, and how has the growth rate changed over the last five decades? Cite sources." },
    { icon: "code", tone: "green", title: "Recent release notes", sub: "Version-specific facts", prompt: "Summarise the most recent major release of the Python programming language, focusing on new features and removals. Cite sources." },
    { icon: "sparkles", tone: "peach", title: "Compare products", sub: "Current pricing", prompt: "Compare the current pricing tiers of three major vector database providers. Cite sources and note the date of the information." },
  ],
  image: [
    { icon: "sparkles", tone: "lavender", title: "Cinematic still", sub: "Lighting and lens", prompt: "A lone lighthouse on a basalt cliff during a storm at dusk, dramatic volumetric light through rain, 35mm, shallow depth of field, muted teal and amber palette." },
    { icon: "pen", tone: "peach", title: "Studio portrait", sub: "Soft light, plain backdrop", prompt: "Studio portrait of an elderly bookbinder with deep wrinkles and ink-stained fingers, soft window light, plain warm grey backdrop, 85mm portrait lens, high detail skin texture." },
    { icon: "columns", tone: "blue", title: "Isometric room", sub: "Clean vector look", prompt: "Isometric cutaway of a cosy attic workshop, warm wood and brass tools, soft ambient light, clean vector illustration style, muted pastel palette." },
    { icon: "code", tone: "green", title: "Product shot", sub: "Studio lighting on white", prompt: "Product photograph of a matte black ceramic espresso cup on a pale grey seamless backdrop, single soft key light from the left, subtle contact shadow, ultra sharp." },
  ],
  "image-edit": [
    { icon: "pen", tone: "lavender", title: "Change the weather", sub: "Keep everything else", prompt: "Replace the sky with a dramatic sunset. Keep the buildings, their proportions, and the camera angle exactly as they are." },
    { icon: "sparkles", tone: "blue", title: "Remove an object", sub: "Clean the background", prompt: "Remove the car in the foreground and fill the gap naturally so it is not obvious anything was there." },
    { icon: "columns", tone: "green", title: "Relight the scene", sub: "Change mood only", prompt: "Relight this as golden hour. Preserve all geometry and materials; change only the lighting and colour temperature." },
    { icon: "code", tone: "peach", title: "Convert to a style", sub: "Watercolour look", prompt: "Convert this photograph into a loose watercolour painting while keeping the composition identical." },
  ],
  video: [
    { icon: "swords", tone: "lavender", title: "Slow dolly-in", sub: "Establishing shot", prompt: "A slow dolly-in across a foggy pine forest at dawn, volumetric light rays through the mist, gentle camera movement, cinematic." },
    { icon: "pen", tone: "peach", title: "Timelapse", sub: "Fast natural change", prompt: "Timelapse of clouds racing across a wide desert canyon at sunset, fast-moving shadows, locked-off camera." },
    { icon: "sparkles", tone: "blue", title: "Macro shot", sub: "Shallow depth of field", prompt: "Extreme macro shot of a dewdrop on a spider web, refracting rainbow light, very shallow depth of field, slow focus pull." },
    { icon: "code", tone: "green", title: "City traffic", sub: "Night, long exposure", prompt: "Aerial night view of a city intersection with long-exposure light trails from traffic, wet asphalt reflections, slow forward drift." },
  ],
  copilot: [
    { icon: "code", tone: "blue", title: "Complete a function", sub: "Python type hints", prompt: "def chunk(items: list[dict], size: int) -> Iterator[list[dict]]:" },
    { icon: "code", tone: "green", title: "Write the docstring", sub: "Google-style args", prompt: "\"\"\"Return a new dict with keys sorted case-insensitively.\n\n    Args:\n" },
    { icon: "code", tone: "lavender", title: "Finish a SQL query", sub: "Joins and grouping", prompt: "SELECT c.country, COUNT(*) AS orders\nFROM orders o\n" },
    { icon: "code", tone: "peach", title: "React component", sub: "Typed props, no styling", prompt: "export function Badge({ tone, children }: { tone: 'ok' | 'warn'; children: React.ReactNode }) {" },
    { icon: "code", tone: "grey", title: "Add file attachments", sub: "Support code files (.py,.js,.ts,.html)", prompt: "Upload a Python script or HTML file for coding arena — two models judge the edit." },
  ],
  agents: [
    { icon: "search", tone: "lavender", title: "Research a topic", sub: "Use live web search", prompt: "Research the current state of solid-state batteries for EVs: the leading chemistries being commercialised in 2026, which automakers are using them, and the main remaining limitations. Cite your sources and give a concise, balanced summary." },
    { icon: "chart", tone: "blue", title: "Compare and decide", sub: "Reason with live facts", prompt: "Compare the current pricing and feature tiers of three major cloud storage providers for a small team that needs about 5 TB and strong security. Recommend one, with reasons and sources." },
    { icon: "code", tone: "green", title: "Solve a task", sub: "Combine tools", prompt: "A train leaves Paris at 09:15 heading to Lyon at 220 km/h, and another leaves Lyon at 09:45 heading to Paris at 180 km/h. The distance is 465 km. At what time do they meet, and how far from Paris? Use your calculator, and show the steps." },
    { icon: "sparkles", tone: "peach", title: "Fact-check a claim", sub: "Verify with sources", prompt: "Check whether the claim \"the Great Wall of China is visible from space with the naked eye\" is true. Find trustworthy sources, state the verdict, and explain the nuance." },
  ],
  document: [
    { icon: "book", tone: "lavender", title: "Summarise a clause set", sub: "Dense text, short answer", prompt: "Summarise the obligations imposed on the customer below, the liability cap, and the termination conditions, then flag anything unusual. Quote the clause number for each point.\n\n1. Scope. The Provider grants a non-exclusive right to use the Service.\n2. Fees. Fees are due within 30 days of invoice; late amounts accrue interest at 1.5% monthly.\n3. Liability. Aggregate liability is capped at fees paid in the preceding 12 months.\n4. Termination. Either party may terminate for material breach not cured within 15 days." },
    { icon: "search", tone: "blue", title: "Find every fee", sub: "Quote it verbatim", prompt: "Find every clause below that imposes a monetary fee, and quote each one verbatim with its clause number. Do not paraphrase.\n\n[Paste the text of the relevant sections]" },
    { icon: "scale", tone: "green", title: "Compare two revisions", sub: "Track what changed", prompt: "Compare the two data-retention policies below. List substantive changes only, and say whether any change is unfavourable to the data subject.\n\nREVISION A: Data is retained for 24 months after account closure, then deleted within a further 90 days.\n\nREVISION B: Data is retained for 36 months after account closure, then deleted within a further 30 days. Aggregate anonymised statistics may be retained indefinitely." },
    { icon: "chart", tone: "peach", title: "Answer with evidence", sub: "Quote the supporting sentence", prompt: "Using only the text below, answer: what is the stated purpose of the data collected, and what is the retention period? Quote the sentence that supports each answer, and say so plainly if the text does not specify one.\n\n[Paste the policy text]" },
  ],
};

export function arenaCopy(slug: string): ArenaCopy {
  const base = COPY[slug] ?? {};
  return {
    ...DEFAULT_COPY,
    ...base,
    category_choices: ALL_CATEGORIES,
    suggestions: SUGGESTIONS[slug] ?? SUGGESTIONS.text,
  } as ArenaCopy;
}

export const ARENA_SLUGS = [
  "code",
  "webdev",
  "copilot",
  "vision",
  "search",
  "document",
  "image",
  "image-edit",
  "video",
  "audio",
];
