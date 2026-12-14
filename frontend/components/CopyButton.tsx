"use client";

import { useEffect, useRef, useState } from "react";

export default function CopyButton({ text, label }: { text: string; label?: string }) {
  const [copied, setCopied] = useState(false);
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null);

  useEffect(() => {
    return () => {
      if (timer.current) clearTimeout(timer.current);
    };
  }, []);

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(text);
    } catch {
      return;
    }
    setCopied(true);
    if (timer.current) clearTimeout(timer.current);
    timer.current = setTimeout(() => setCopied(false), 1200);
  };

  return (
    <button
      type="button"
      className={`icon-btn${copied ? " ok" : ""}`}
      onClick={copy}
      title={copied ? "Copied" : `Copy ${label ?? "text"}`}
      aria-label={copied ? "Copied" : `Copy ${label ?? "text"}`}
    >
      {copied ? "✓" : "⧉"}
    </button>
  );
}
