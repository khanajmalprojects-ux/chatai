"use client";

import { useEffect, useState } from "react";

export type ToastType = "success" | "error" | "info" | "warning";

interface ToastItem {
  id: number;
  message: string;
  type: ToastType;
}

let nextId = 0;

export function showToast(message: string, type: ToastType = "info") {
  window.dispatchEvent(
    new CustomEvent("app-toast", {
      detail: { id: nextId++, message, type },
    }),
  );
}

export default function ToastProvider() {
  const [toasts, setToasts] = useState<ToastItem[]>([]);

  useEffect(() => {
    const handleToast = (e: Event) => {
      const detail = (e as CustomEvent).detail as ToastItem;
      setToasts((prev) => [...prev, detail]);
      setTimeout(() => {
        setToasts((prev) => prev.filter((t) => t.id !== detail.id));
      }, 4000);
    };

    window.addEventListener("app-toast", handleToast);
    return () => window.removeEventListener("app-toast", handleToast);
  }, []);

  const dismiss = (id: number) => {
    setToasts((prev) => prev.filter((t) => t.id !== id));
  };

  const typeColor: Record<ToastType, string> = {
    success: "var(--ok)",
    error: "var(--danger)",
    info: "var(--accent)",
    warning: "var(--warn)",
  };

  const typeIcon: Record<ToastType, string> = {
    success: "✓",
    error: "✕",
    info: "ℹ",
    warning: "⚠",
  };

  if (toasts.length === 0) return null;

  return (
    <div
      style={{
        position: "fixed",
        bottom: 20,
        right: 20,
        display: "flex",
        flexDirection: "column",
        gap: 8,
        zIndex: 1000,
        maxWidth: 320,
      }}
    >
      {toasts.map((toast) => (
        <div
          key={toast.id}
          style={{
            background: "var(--surface)",
            border: "1px solid var(--border)",
            borderLeft: `4px solid ${typeColor[toast.type]}`,
            borderRadius: "8px",
            padding: "12px 16px",
            boxShadow: "var(--shadow-pop)",
            display: "flex",
            alignItems: "center",
            gap: 10,
            animation: "fadeUp 0.3s var(--ease)",
          }}
          role="alert"
        >
          <span
            style={{
              color: typeColor[toast.type],
              fontWeight: 600,
              fontSize: 16,
            }}
          >
            {typeIcon[toast.type]}
          </span>
          <span style={{ flex: 1, fontSize: 14, color: "var(--ink)" }}>
            {toast.message}
          </span>
          <button
            onClick={() => dismiss(toast.id)}
            style={{
              background: "none",
              border: "none",
              cursor: "pointer",
              color: "var(--muted)",
              fontSize: 14,
              padding: 4,
            }}
            aria-label="Dismiss"
          >
            ×
          </button>
        </div>
      ))}
    </div>
  );
}
