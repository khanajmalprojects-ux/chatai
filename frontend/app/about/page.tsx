import Link from "next/link";
import ContentPage from "@/components/ContentPage";

export default function AboutPage() {
  return (
    <ContentPage eyebrow="About" title="About chataiopensource.com">
      <section className="content-section">
        <h2>Our Mission</h2>
        <p>
          chataiopensource.com is a self-hosted, open-source platform for comparing
          AI models through blind, anonymous battles. We believe that transparent,
          community-driven evaluation is essential for advancing AI technology
          responsibly.
        </p>
      </section>

      <section className="content-section">
        <h2>How It Works</h2>
        <p>
          When you submit a prompt, two randomly selected models respond side-by-side
          without revealing their identities. You vote on which response is better (or
          if it&apos;s a tie), and these votes are used to calculate Elo ratings that
          power our leaderboard.
        </p>
        <p>
          This blind testing methodology reduces bias and ensures that models are
          evaluated based on the quality of their responses rather than brand
          recognition or prior expectations.
        </p>
      </section>

      <section className="content-section">
        <h2>Technology Stack</h2>
        <p>chataiopensource.com is built with simplicity and self-hosting in mind:</p>
        <ul>
          <li><strong>Backend:</strong> PHP 8+ with PDO/SQLite database</li>
          <li><strong>Frontend:</strong> Vanilla HTML, CSS, and JavaScript (no frameworks)</li>
          <li><strong>Model APIs:</strong> OpenAI-compatible API calls to free-tier providers</li>
          <li><strong>Rating System:</strong> Elo rating algorithm with K=32, starting at 1000</li>
        </ul>
      </section>

      <section className="content-section">
        <h2>Privacy &amp; Data</h2>
        <p>
          Your battles and votes are stored locally in your deployment&apos;s database.
          We do not track personal information or send your data to third-party
          analytics services. Prompts are sent only to the configured model providers
          for processing.
        </p>
      </section>

      <section className="content-section">
        <h2>Open Source</h2>
        <p>
          This project is open source and available for self-hosting. You can
          customize it, add your own models, and run it on your own
          infrastructure. The code is transparent, and the evaluation
          methodology is open for scrutiny.
        </p>
      </section>

      <section className="content-section">
        <h2>AI for Business</h2>
        <p>
          Beyond the open-source arena, teams that want a working AI product can
          get hands-on help getting one running on their own infrastructure. The
          managed install gets you self-hosted, verified, and walked through — on
          your server or VPS — and the ongoing priority support covers config
          changes, model setup, bug triage, and advice when you need it.
        </p>
        <p>
          Prefer to build rather than use off the shelf? Custom builds add a
          model, an arena, a branded look, or your own providers on top of the
          base. Details and pricing live on the{" "}
          <Link className="text-link" href="/support">Support</Link> page.
        </p>
      </section>

      <section className="content-section">
        <h2>License</h2>
        <p>
          chataiopensource is released under the <strong>MIT License</strong> — a
          permissive, open-source license. You are free to use, modify, and
          distribute the code, subject to the license terms. See the full
          text on the <Link className="text-link" href="/terms">Terms of Service</Link>.
        </p>
        <pre className="license-block">
{`Copyright (c) ${new Date().getFullYear()} Chatai OpenSource Contributors

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in
all copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.`}
        </pre>
      </section>

      <section className="content-section">
        <h2>Support &amp; Contributing</h2>
        <p>
          As a community-driven project, we welcome feedback, bug reports, and
          contributions. Whether you&apos;re a developer who wants to improve the
          code or a user who wants to help test models, your participation makes
          chataiopensource.com better for everyone. The project runs on donations
          and paid setup help — if it is useful to you, please consider
          <Link className="text-link" href="/support"> supporting it</Link>.
        </p>
        <div className="content-actions">
          <Link href="/support" className="btn btn-grad btn-sm">Support this project</Link>
          <Link href="/terms" className="btn btn-ghost btn-sm">Read the license</Link>
        </div>
      </section>

      <div className="content-actions">
        <Link href="/how-it-works">How it works</Link>
        <span className="separator">·</span>
        <Link href="/privacy">Privacy Policy</Link>
        <span className="separator">·</span>
        <Link href="/terms">Terms of Service</Link>
        <span className="separator">·</span>
        <Link href="/">Start a battle</Link>
      </div>
    </ContentPage>
  );
}
