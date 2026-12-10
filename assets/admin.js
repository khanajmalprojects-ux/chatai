document.addEventListener('DOMContentLoaded', () => {
  const loginForm = document.getElementById('login-form-element');
  const loginError = document.getElementById('login-error');
  const adminContent = document.getElementById('admin-content');
  const addModelForm = document.getElementById('add-model-form');
  const addModelError = document.getElementById('add-model-error');
  const addModelSuccess = document.getElementById('add-model-success');
  const modelsTbody = document.getElementById('models-tbody');
  const healthCard = document.getElementById('health-card');
  const healthTbody = document.getElementById('health-tbody');
  const healthTotal = document.getElementById('health-total');
  const votesTbody = document.getElementById('votes-tbody');

  if (!loginForm || !adminContent || !addModelForm || !modelsTbody || !votesTbody) {
    return;
  }

  function setLoginError(message) {
    if (!loginError) return;
    loginError.hidden = !message;
    loginError.textContent = message || '';
  }

  // A short admin secret guards model deletion and every recorded prompt, so
  // a weak one gets a banner instead of silence. Idempotent: login and the
  // session-restore path both call it, and the server flag arrives on both.
  // Built with DOM APIs and static text only, so there is nothing to escape.
  let weakBannerShown = false;
  function showWeakPasswordBanner() {
    if (!adminContent || weakBannerShown) return;
    weakBannerShown = true;
    const banner = document.createElement('div');
    banner.id = 'admin-weak-password';
    banner.className = 'battle-notice is-warn';
    banner.setAttribute('role', 'note');
    const text = document.createElement('span');
    text.textContent = 'The admin password is short. Set a longer CHATAIOPS_ADMIN_PASSWORD in .env and restart the server.';
    banner.appendChild(text);
    if (typeof adminContent.prepend === 'function') {
      adminContent.prepend(banner);
    } else {
      adminContent.appendChild(banner);
    }
  }

  function setAddModelMessage(type, message) {
    if (addModelError) {
      addModelError.hidden = type !== 'error';
      addModelError.textContent = type === 'error' ? message : '';
    }

    if (addModelSuccess) {
      addModelSuccess.hidden = type !== 'success';
      addModelSuccess.textContent = type === 'success' ? message : '';
    }
  }

  function escapeHtml(value) {
    const div = document.createElement('div');
    div.textContent = String(value ?? '');
    return div.innerHTML;
  }

  // Per-session CSRF token. api/admin.php rejects any mutating request without
  // it. Obtained from ?action=status after login and re-sent on every POST.
  let csrfToken = '';

  async function callAdminApi(payload) {
    // Login itself is the one action that cannot carry the token: the session
    // that owns it does not exist yet.
    if (payload.action !== 'login') {
      if (!csrfToken) {
        await refreshCsrfToken();
      }
      payload.csrf_token = csrfToken;
    }

    const response = await fetch('api/admin.php', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
      },
      credentials: 'same-origin',
      body: JSON.stringify(payload),
    });

    const data = await response.json();
    if (!response.ok || !data.ok) {
      // A 403 on the token means the session rotated (re-login) or the page sat
      // open long enough to be stale. Drop the cached token so the next attempt
      // re-fetches instead of failing forever with the same value.
      if (response.status === 403) {
        csrfToken = '';
      }
      throw new Error(data.error || 'Request failed.');
    }

    if (data.csrf_token) {
      csrfToken = data.csrf_token;
    }

    return data;
  }

  async function refreshCsrfToken() {
    const response = await fetch('api/admin.php?action=status', {
      method: 'GET',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    });
    const data = await response.json();
    csrfToken = data.csrf_token || '';
    return csrfToken;
  }

  async function fetchAdminData() {
    const request = async (action) => {
      const response = await fetch(`api/admin.php?action=${encodeURIComponent(action)}`, {
        method: 'GET',
        credentials: 'same-origin',
        headers: {
          'Accept': 'application/json',
        },
      });

      const data = await response.json();
      if (!response.ok || !data.ok) {
        throw new Error(data.error || 'Unable to fetch admin data.');
      }
      return data;
    };

    // provider_health is fetched alongside the rest rather than lazily, so the
    // panel cannot be left showing a stale "all clear" from an earlier load. A
    // failure here is not fatal: the models and votes tables are still worth
    // showing, so the health request degrades to an empty panel instead of
    // blanking the whole admin view.
    const [models, votes, feedback, health] = await Promise.all([
      request('models'),
      request('votes'),
      request('feedback_summary'),
      request('provider_health').catch(() => null),
    ]);
    return { models: models.models || [], votes: votes.votes || [], feedback, health, weakPassword: !!models.weak_password };
  }

  function renderModels(models) {
    if (!models.length) {
      modelsTbody.innerHTML = '<tr><td colspan="6" class="loading">No models configured.</td></tr>';
      return;
    }

    modelsTbody.innerHTML = models.map((model) => `
      <tr>
        <td>${model.id}</td>
        <td>${escapeHtml(model.name)}</td>
        <td>${escapeHtml(model.provider)}</td>
        <td>${Number(model.elo_rating || 1000).toFixed(1)}</td>
        <td>${model.active ? 'Yes' : 'No'}</td>
        <td>
          <button class="button button-secondary" data-toggle-model="${model.id}" data-active="${model.active ? 0 : 1}">
            ${model.active ? 'Disable' : 'Enable'}
          </button>
        </td>
      </tr>
    `).join('');

    modelsTbody.querySelectorAll('[data-toggle-model]').forEach((button) => {
      button.addEventListener('click', async () => {
        const id = Number(button.getAttribute('data-toggle-model'));
        const active = Number(button.getAttribute('data-active'));

        try {
          await callAdminApi({ action: 'set_active', id, active });
          await loadAdminView();
        } catch (error) {
          setAddModelMessage('error', error.message);
        }
      });
    });
  }

  function renderVotes(votes) {
    if (!votes.length) {
      votesTbody.innerHTML = '<tr><td colspan="10" class="table-empty">No votes recorded yet.</td></tr>';
      return;
    }

    votesTbody.innerHTML = votes.map((vote) => {
      const styleParts = [];
      if (vote.style_preset && vote.style_preset !== 'default') styleParts.push(vote.style_preset);
      if (vote.style_prompt) styleParts.push('custom');
      if (vote.temperature !== null && vote.temperature !== '') styleParts.push('t=' + Number(vote.temperature).toFixed(1));
      const styleLabel = styleParts.length ? styleParts.join(' · ') : '—';

      const feedback = Array.isArray(vote.feedback) ? vote.feedback : [];
      const feedbackLabel = feedback.length ? feedback.join(', ') : '—';

      return `
        <tr>
          <td>${vote.id}</td>
          <td>${escapeHtml(vote.model_a_name)}</td>
          <td>${escapeHtml(vote.model_b_name)}</td>
          <td>${escapeHtml(vote.winner_label)}</td>
          <td>${escapeHtml(vote.category || 'overall')}</td>
          <td>${escapeHtml(styleLabel)}</td>
          <td>${escapeHtml(vote.temperature !== null && vote.temperature !== '' ? Number(vote.temperature).toFixed(1) : '—')}</td>
          <td title="${escapeHtml(feedbackLabel)}">${escapeHtml(feedbackLabel)}</td>
          <td>${escapeHtml(vote.status || (vote.winner_label === 'Pending' ? 'pending' : 'decided'))}</td>
          <td>${escapeHtml(vote.timestamp)}</td>
        </tr>
      `;
    }).join('');
  }

  function renderFeedback(feedback) {
    const card = document.getElementById('feedback-card');
    const totalEl = document.getElementById('feedback-total');
    const bars = document.getElementById('feedback-bars');
    if (!card || !bars) return;

    const summary = (feedback && feedback.summary) || { total: 0, by_reason: [] };
    const labels = (feedback && feedback.reasons) || {};

    if (!summary.total) {
      if (totalEl) totalEl.textContent = 'No feedback recorded yet.';
      bars.innerHTML = '<p class="table-empty">Reasons will appear here once users tag their votes.</p>';
      card.hidden = false;
      return;
    }

    if (totalEl) {
      totalEl.textContent = `${summary.total} reason${summary.total === 1 ? '' : 's'} tagged across recent votes.`;
    }
    bars.innerHTML = (summary.by_reason || []).map((row) => {
      const label = labels[row.slug] || row.slug;
      const width = Math.max(2, Math.min(100, Number(row.share) || 0));
      return `
        <div class="feedback-bar-row">
          <span class="feedback-bar-label" title="${escapeHtml(row.slug)}">${escapeHtml(label)}</span>
          <span class="feedback-bar-track"><span class="feedback-bar-fill" style="width:${width}%"></span></span>
          <span class="feedback-bar-count">${Number(row.count)} · ${Number(row.share).toFixed(1)}%</span>
        </div>
      `;
    }).join('');
    card.hidden = false;
  }

  // Which providers are failing right now, and how long each is being held back.
  //
  // The alternative is an arena that quietly gets quieter as models fall over,
  // with nothing in the UI saying why. A 402 here usually means the account has no
  // credit and the model is permanently unusable, which is worth acting on; a 429
  // is a free-tier rate limit that clears on its own. The two are separated by the
  // HTTP column so that distinction is visible without reading the error text.
  function renderHealth(health) {
    if (!healthCard || !healthTbody) return;
    const open = (health && health.open) || [];
    const pool = (health && health.pool) || 0;
    const usable = (health && health.usable) || 0;
    const affecting = (health && health.affecting_rotation) || 0;

    if (!health) {
      healthCard.hidden = false;
      if (healthTotal) healthTotal.textContent = 'Provider health is unavailable.';
      healthTbody.innerHTML = '<tr><td colspan="6" class="table-empty">Could not load provider health.</td></tr>';
      return;
    }

    if (healthTotal) {
      // "pool" already includes the held-back models, so the denominator is pool -
      // not pool + open. Adding them reported a total larger than the number of
      // models that exist.
      const plural = (n) => `model${n === 1 ? '' : 's'}`;
      if (open.length === 0) {
        healthTotal.textContent = `All providers healthy \u2014 ${usable} of ${pool} ${plural(pool)} in rotation.`;
      } else if (affecting === 0) {
        // Every open circuit is on a model that is already deactivated or deleted,
        // so nothing in rotation is being held back. Saying "N models held back"
        // without this would be crying wolf on every page load.
        healthTotal.textContent = `All ${pool} ${plural(pool)} in rotation are healthy. `
          + `${open.length} deactivated or deleted model${open.length === 1 ? ' is' : 's are'} still cooling down, which costs no battles.`;
      } else {
        healthTotal.textContent = `${affecting} of ${pool} ${plural(pool)} currently held back, ${usable} in rotation.`;
      }
    }

    if (open.length === 0) {
      healthTbody.innerHTML = '<tr><td colspan="6" class="table-empty">No open circuits. Every configured model is being tried.</td></tr>';
    } else {
      healthTbody.innerHTML = open.map((row) => {
        const mins = Math.max(1, Math.ceil((row.seconds_left || 0) / 60));
        const status = row.status || 0;
        const statusText = status === 0 ? 'net' : String(status);
        return `
          <tr>
            <td>${escapeHtml(row.model_name)}</td>
            <td>${escapeHtml(row.provider)}</td>
            <td>${escapeHtml(statusText)}</td>
            <td>${mins} min</td>
            <td>${Number(row.fail_count || 0)}</td>
            <td>${escapeHtml(row.error || '')}</td>
            <td>${row.in_rotation ? 'Yes' : 'No'}</td>
          </tr>
        `;
      }).join('');
    }
    healthCard.hidden = false;
  }

  async function loadAdminView() {
    try {
      const data = await fetchAdminData();
      if (data.weakPassword) showWeakPasswordBanner();
      renderModels(data.models || []);
      renderVotes(data.votes || []);
      renderFeedback(data.feedback);
      renderHealth(data.health);
    } catch (error) {
      setAddModelMessage('error', error.message);
    }
  }

  loginForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    const passwordField = document.getElementById('admin-password');
    const password = passwordField ? passwordField.value : '';

    try {
      const result = await callAdminApi({ action: 'login', password });
      if (result && result.weak_password) showWeakPasswordBanner();
      adminContent.hidden = false;
      loginForm.parentElement.hidden = true;
      setLoginError('');
      // callAdminApi caches the token from the login response; make sure it is
      // present even if that response predates the token field.
      if (!csrfToken) {
        await refreshCsrfToken();
      }
      await loadAdminView();
    } catch (error) {
      setLoginError(error.message);
    }
  });

  addModelForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    setAddModelMessage('');

    const payload = {
      action: 'add_model',
      name: document.getElementById('new-name')?.value || '',
      provider: document.getElementById('new-provider')?.value || '',
      api_model_id: document.getElementById('new-api-model-id')?.value || '',
      api_endpoint: document.getElementById('new-api-endpoint')?.value || '',
      api_key_env_var: document.getElementById('new-api-key-env-var')?.value || '',
      active: Number(document.getElementById('new-active')?.value || 1),
      org: document.getElementById('new-org')?.value || '',
      license: document.getElementById('new-license')?.value || '',
      params: document.getElementById('new-params')?.value || '',
      context_length: document.getElementById('new-context')?.value || '',
      min_output_tokens: document.getElementById('new-min-output')?.value || '',
      release_date: document.getElementById('new-release')?.value || '',
      model_type: document.getElementById('new-model-type')?.value || 'chat',
      supports_vision: document.getElementById('new-vision')?.value || '',
      input_price_per_1M: document.getElementById('new-price-in')?.value || '',
      output_price_per_1M: document.getElementById('new-price-out')?.value || '',
      is_codename: document.getElementById('new-codename')?.value || '',
      codename_label: document.getElementById('new-codename-label')?.value || '',
    };

    try {
      await callAdminApi(payload);
      addModelForm.reset();
      setAddModelMessage('success', 'Model added successfully.');
      await loadAdminView();
    } catch (error) {
      setAddModelMessage('error', error.message);
    }
  });

  // Prime the CSRF token before anything else, so a page that loads already
  // logged in can issue mutating requests immediately.
  refreshCsrfToken()
    .then(async () => {
      const response = await fetch('api/admin.php?action=status', {
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
      });
      const data = await response.json().catch(() => ({}));
      if (response.ok && data.ok && data.logged_in) {
        if (data.csrf_token) {
          csrfToken = data.csrf_token;
        }
        adminContent.hidden = false;
        loginForm.parentElement.hidden = true;
        return loadAdminView();
      }
      return null;
    })
});
