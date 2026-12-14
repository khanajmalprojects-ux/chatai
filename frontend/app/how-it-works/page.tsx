import Link from "next/link";
import ContentPage from "@/components/ContentPage";

export default function HowItWorksPage() {
  return (
    <ContentPage eyebrow="How it works" title="From a prompt to a ranking">
      <ol className="steps">
        <li>
          <h2>Ask anything</h2>
          <p>Type a real task — writing, coding, reasoning, planning. Battle mode is selected by default.</p>
        </li>
        <li>
          <h2>Compare answers</h2>
          <p>Two anonymous models respond side by side. You do not see names until you vote.</p>
        </li>
        <li>
          <h2>Vote</h2>
          <p>Pick A, B, a tie, or both bad. Only anonymous Battle votes update Elo (K=32, start at 1000).</p>
        </li>
        <li>
          <h2>Names are revealed</h2>
          <p>After you vote, both models are named and you can start a new chat from the rail.</p>
        </li>
      </ol>

      <p className="lede">
        This project is a self-hosted replica of{" "}
        <a href="https://arena.ai" target="_blank" rel="noopener noreferrer">arena.ai</a>{" "}
        (formerly lmarena.com), using free-tier OpenAI-compatible APIs and on-device
        demo models when keys are missing.
      </p>

      <div className="content-actions">
        <Link href="/" className="btn btn-secondary btn-sm">Start a battle</Link>
        <Link href="/about">About this project</Link>
      </div>
    </ContentPage>
  );
}
