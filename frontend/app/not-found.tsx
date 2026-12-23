import Link from "next/link";

export default function NotFound() {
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
      <meta name="robots" content="noindex, nofollow" />
      <div style={{ fontSize: 48, marginBottom: 16 }}>🔍</div>
      <h1 style={{ fontSize: 24, marginBottom: 8 }}>Page not found</h1>
      <p className="muted" style={{ marginBottom: 24 }}>
        The page you are looking for does not exist or has been moved.
      </p>
      <Link href="/" className="btn btn-grad">
        Back to home
      </Link>
    </div>
  );
}
