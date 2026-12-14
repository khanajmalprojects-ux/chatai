"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import ContentPage from "@/components/ContentPage";
import { fetchLeaderboard } from "@/lib/api";
import type { DatasetStats } from "@/lib/types";

const FIELDS: [string, string, string][] = [
  ["prompt", "The text you sent, cleaned and truncated.", "No"],
  ["response_a / response_b", "Both model replies, in full.", "No"],
  ["model_a_id / model_b_id", "Which models answered. Hidden from you until after you vote.", "No"],
  ["winner_id", "Which side you chose, or null for a tie.", "No"],
  ["both_bad", "1 when you flagged both responses as unusable.", "No"],
  ["category", "The prompt category, from a fixed list.", "No"],
  ["temperature / max_tokens", "The sampling settings the battle ran under.", "No"],
  ["style_preset / style_prompt", "The style you chose. Your own words, so treat it as yours.", "Yes, if you typed it"],
  ["client_ip", "Your IP address at the time of the vote. Truncated to 45 characters.", "Yes"],
  ["vote_feedback", "Why you picked that side, from a fixed list of reasons.", "No"],
];

const EXCLUDED = [
  "No accounts, no login, no email address.",
  "The application sets no cookies of its own and runs no analytics. The reference pages (this one, blog, FAQ, About, leaderboard) load a third-party ad tag; the battle, comparison, direct chat, shared battle and admin pages load no third-party JavaScript at all.",
  "No prompt is shared with anyone for any purpose other than calling the two models.",
  "The model provider does receive your prompt and the conversation history, because that is what answering it requires.",
];

type StatTile = { label: string; key: keyof DatasetStats };
const TILES: StatTile[] = [
  { label: "Battles started", key: "battles" },
  { label: "Votes recorded", key: "voted" },
  { label: "Conversation turns", key: "turns" },
  { label: "Models competing", key: "models" },
];

export default function DatasetsPage() {
  const [stats, setStats] = useState<DatasetStats | null>(null);

  useEffect(() => {
    fetchLeaderboard()
      .then((r) => {
        if (r.dataset) setStats(r.dataset);
      })
      .catch(() => {});
  }, []);

  const maxCategory = stats?.by_category.reduce((m, c) => Math.max(m, c.total), 0) ?? 0;

  return (
    <ContentPage
      eyebrow="Datasets"
      title="What the arena records"
      lede="Anonymous comparisons are only useful as data if you know exactly what was kept. Here is the full list, including the two fields that can contain something you wrote or something about you."
    >
      <section className="doc-section">
        <h2>This deployment right now</h2>
        <div className="stats-grid">
          {TILES.map((t) => (
            <div className="stat-card" key={t.key}>
              <span className="stat-value">{stats ? stats[t.key].toLocaleString() : "…"}</span>
              <span className="stat-label">{t.label}</span>
            </div>
          ))}
        </div>
        <p className="doc-note">
          {stats ? (
            <>
              <strong>{stats.feedback.toLocaleString()}</strong> feedback reason{stats.feedback === 1 ? "" : "s"} recorded across{" "}
              <strong>{stats.categories.toLocaleString()}</strong> prompt categories.
            </>
          ) : (
            "Counts are loading from the arena's database."
          )}
        </p>
      </section>

      <section className="doc-section">
        <h2>Where the battles went</h2>
        {!stats ? (
          <p className="doc-note">Loading category breakdown…</p>
        ) : stats.by_category.length === 0 ? (
          <p className="doc-note">No votes recorded yet, so there is nothing to break down.</p>
        ) : (
          <ul className="bar-list">
            {stats.by_category.map((c) => (
              <li className="bar-row" key={c.slug}>
                <span className="bar-label">{c.label}</span>
                <span className="bar-track">
                  <span
                    className="bar-fill"
                    style={{ width: maxCategory > 0 ? `${Math.round((c.total / maxCategory) * 100)}%` : "0%" }}
                  />
                </span>
                <span className="bar-value">{c.total.toLocaleString()}</span>
              </li>
            ))}
          </ul>
        )}
      </section>

      <section className="doc-section">
        <h2>Every field, one by one</h2>
        <div className="table-scroll">
          <table className="data-table">
            <thead>
              <tr>
                <th scope="col">Field</th>
                <th scope="col">What it holds</th>
                <th scope="col">Can identify you?</th>
              </tr>
            </thead>
            <tbody>
              {FIELDS.map(([name, holds, identifies]) => (
                <tr key={name}>
                  <th scope="row"><code>{name}</code></th>
                  <td>{holds}</td>
                  <td>
                    {identifies === "No" ? (
                      <span className="pill pill-safe">No</span>
                    ) : (
                      <span className="pill pill-warn">{identifies}</span>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </section>

      <section className="doc-section">
        <h2>What is never collected</h2>
        <ul className="doc-list">
          {EXCLUDED.map((item) => (
            <li key={item}>{item}</li>
          ))}
        </ul>
      </section>

      <section className="doc-section">
        <h2>Getting the data out</h2>
        <p>Everything lives in one SQLite file, so an export is a file copy. Stop the web server first, or copy the file and the <code>-wal</code> and <code>-shm</code> files beside it.</p>
        <pre className="code-block"><code>{`# a consistent snapshot
sqlite3 database.db ".backup 'arena-snapshot.db'

# or the schema and rows as SQL
sqlite3 database.db .dump > arena.sql

# just the votes
sqlite3 -header -csv database.db \\
  "SELECT id, model_a_id, model_b_id, winner_id, both_bad, category, temperature, voted_at FROM votes"`}</code></pre>
        <p className="doc-note">To drop everything and start over, delete <code>database.db</code> and reload <code>schema.sql</code>. To upgrade an existing database instead, run <code>php migrate.php</code>.</p>
      </section>

      <footer className="doc-footer">
        <p>
          Questions about how any of this is used? The <Link className="text-link" href="/faq">FAQ</Link> covers voting and ratings, and <Link className="text-link" href="/about">about</Link> covers the project itself.
        </p>
      </footer>
    </ContentPage>
  );
}
