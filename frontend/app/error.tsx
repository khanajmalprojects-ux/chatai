"use client";

import { useEffect } from "react";

export default function Error({
  error,
  reset,
}: {
  error: Error & { digest?: string };
  reset: () => void;
}) {
  useEffect(() => {
    console.error(error);
  }, [error]);

  return (
    <div
      style={{
        display: "flex",
        flexDirection: "column",
        alignItems: "center",
        justifyContent: "center",
        minHeight: "60vh",
        textAlign: "center",
        padding: "40px 20px",
      }}
    >
      <div style={{ fontSize: 48, marginBottom: 16 }}>😵</div>
      <h1 style={{ fontSize: 24, marginBottom: 8 }}>Something went wrong</h1>
      <p className="muted" style={{ marginBottom: 24 }}>
        {error.message || "An unexpected error occurred."}
      </p>
      <button className="btn" onClick={() => reset()}>
        Try again
      </button>
    </div>
  );
}
