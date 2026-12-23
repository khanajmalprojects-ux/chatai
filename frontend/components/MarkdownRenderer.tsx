"use client";

/**
 * Minimal markdown renderer for battle response cards.
 * Handles: bold (**text**), italic (*text*), fenced code blocks (```lang),
 * inline code (`code`), unordered/ordered lists, headings, paragraphs, and line breaks.
 * No external dependencies - keeps the frontend zero-build.
 */
export default function MarkdownRenderer({ children }: { children?: string }) {
  if (!children) return null;
  const html = markdownToHtml(children);
  return <div className="lm-markdown" dangerouslySetInnerHTML={{ __html: html }} />;
}

function markdownToHtml(text: string): string {
  // Escape HTML first so user content is safe, then we re-inject our own tags.
  let out = escapeHtml(text);

  // Fenced code blocks (```lang ... ```)
  out = out.replace(
    /```([\w-]*)\n([\s\S]*?)```/g,
    (_match, lang, code) => {
      const langClass = lang ? ` language-${escapeHtml(lang)}` : "";
      return `<pre><code class="lm-code-block${langClass}">${escapeHtml(
        code.trimEnd()
      )}</code></pre>`;
    }
  );

  // Headings
  out = out.replace(/^#{1,6}\s(.+)$/gm, (m, content) => {
    const level = m.match(/^#+/)?.[0].length ?? 1;
    return `<h${level}>${content}</h${level}>`;
  });

  // Bold: **text**
  out = out.replace(/\*\*(.+?)\*\*/g, "<strong>$1</strong>");
  // Italic: *text* (but not already inside <strong>)
  out = out.replace(/\*(.+?)\*/g, "<em>$1</em>");
  // Inline code: `code`
  out = out.replace(/`([^`]+)`/g, "<code>$1</code>");

  // Lists: lines starting with -, *, or +
  out = out.replace(
    /^([ \t]*)[-*+]\s(.+)$/gm,
    (_match, indent, content) => {
      const depth = (indent.match(/\t/g) || []).length + 1;
      return `<li style="margin-left:${depth * 16}px">${content}</li>`;
    }
  );
  // Wrap consecutive <li> lines in <ul>
  out = out.replace(/(<li>[\s\S]*?<\/li>(\n<li>[\s\S]*?<\/li>)*)/g, (block) => {
    return `<ul>${block}</ul>`;
  });

  // Ordered lists: lines starting with 1. 2. etc.
  out = out.replace(
    /^([ \t]*)\d+\.\s(.+)$/gm,
    (_match, indent, content) => {
      const depth = (indent.match(/\t/g) || []).length + 1;
      return `<li style="margin-left:${depth * 16}px">${content}</li>`;
    }
  );
  out = out.replace(/(<li>[\s\S]*?<\/li>(\n<li>[\s\S]*?<\/li>)*)/g, (block) => {
    return `<ol>${block}</ol>`;
  });

  // Paragraphs: split on blank lines, wrap non-block content in <p>
  const blocks = out.split(/\n\s*\n/);
  const result = blocks
    .map((block) => {
      const trimmed = block.trim();
      if (!trimmed) return "";
      if (
        trimmed.startsWith("<h") ||
        trimmed.startsWith("<pre") ||
        trimmed.startsWith("<ul>") ||
        trimmed.startsWith("<ol>")
      ) {
        return trimmed;
      }
      return `<p>${trimmed.replace(/\n/g, "<br>")}</p>`;
    })
    .join("");

  return result;
}

function escapeHtml(s: string): string {
  return s
    .replace(/&/g, "&amp;")
    .replace(/</g, "&lt;")
    .replace(/>/g, "&gt;")
    .replace(/"/g, "&quot;")
    .replace(/'/g, "&#039;");
}
