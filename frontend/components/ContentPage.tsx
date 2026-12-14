import type { ReactNode } from "react";

export default function ContentPage({
  eyebrow,
  title,
  lede,
  children,
}: {
  eyebrow?: string;
  title: string;
  lede?: ReactNode;
  children: ReactNode;
}) {
  return (
    <div className="content-page">
      <header className="content-hero">
        {eyebrow && <p className="eyebrow">{eyebrow}</p>}
        <h1>{title}</h1>
        {lede && <p className="lead">{lede}</p>}
      </header>
      <div className="content-body">{children}</div>
    </div>
  );
}
