export function SkeletonRow({ width = "100%", height = 16 }: { width?: string; height?: number }) {
  return (
    <div
      className="skeleton"
      style={{
        width,
        height,
        borderRadius: 6,
        background: "var(--surface-3)",
        animation: "shimmer 1.4s ease-in-out infinite",
      }}
    />
  );
}

export function SkeletonTable({ rows = 8 }: { rows?: number }) {
  return (
    <div style={{ display: "flex", flexDirection: "column", gap: 10, marginTop: 16 }}>
      {Array.from({ length: rows }).map((_, i) => (
        <div key={i} style={{ display: "flex", gap: 12, alignItems: "center" }}>
          <SkeletonRow width="32px" height={20} />
          <SkeletonRow width={`${55 - (i % 3) * 8}%`} height={18} />
          <SkeletonRow width="80px" height={16} />
          <SkeletonRow width="60px" height={16} />
        </div>
      ))}
    </div>
  );
}

export function SkeletonCards({ count = 3 }: { count?: number }) {
  return (
    <div className="grid grid-2" style={{ marginTop: 16 }}>
      {Array.from({ length: count }).map((_, i) => (
        <div key={i} className="card" style={{ display: "flex", flexDirection: "column", gap: 10 }}>
          <SkeletonRow width="60%" height={20} />
          <SkeletonRow width="100%" height={14} />
          <SkeletonRow width="80%" height={14} />
          <SkeletonRow width="40%" height={14} />
        </div>
      ))}
    </div>
  );
}
