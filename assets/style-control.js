/**
 * chataiopensource - composer style controls.
 *
 * Owns the temperature dial and the style-prompt panel, and exposes the chosen
 * values for the battle request. Deliberately self-contained: it publishes
 * window.arenaStyle and script.js only has to merge arenaStyle.payload() into
 * the request body, so the composer wiring stays in one place.
 *
 * The panel is hidden until api/config.php confirms the deployment has presets.
 * On a database that has not been migrated the control is simply absent rather
 * than broken, and the battle still sends with server defaults.
 */
(function () {
    'use strict';

    const $ = (id) => document.getElementById(id);

    const state = {
        presets: [],
        limits: {
            prompt_max: 600,
            temperature_min: 0,
            temperature_max: 2,
            temperature_step: 0.1,
            default_temperature: 0.7
        },
        open: false
    };

    const els = {};

    /* Helpers --------------------------------------------------------------- */

    const clamp = (value, min, max) => Math.min(max, Math.max(min, value));

    /**
     * Round to the slider's step so the displayed value and the submitted value
     * cannot disagree because of float arithmetic.
     */
    const quantise = (value) => {
        const step = state.limits.temperature_step || 0.1;
        return Number((Math.round(value / step) * step).toFixed(2));
    };

    const currentTemperature = () => {
        if (!els.temperature) return state.limits.default_temperature;
        return quantise(parseFloat(els.temperature.value));
    };

    const currentPrompt = () => (els.prompt ? els.prompt.value.trim() : '');

    const currentPreset = () => (els.preset ? els.preset.value : 'default');

    /**
     * A short label for the collapsed toggle, so the current setting stays
     * visible after the panel is closed.
     */
    const activeSummary = () => {
        const parts = [];
        const slug = currentPreset();
        const preset = state.presets.find((p) => p.slug === slug);
        if (preset && preset.slug !== 'default') parts.push(preset.label);
        if (currentPrompt()) parts.push('custom');
        const temp = currentTemperature();
        if (Math.abs(temp - state.limits.default_temperature) > 0.001) {
            parts.push('temp ' + temp.toFixed(1));
        }
        return parts;
    };

    const renderToggleLabel = () => {
        if (!els.toggleLabel) return;
        const parts = activeSummary();
        els.toggleLabel.textContent = parts.length ? 'Style · ' + parts.join(' · ') : 'Style';
    };

    const renderPromptCount = () => {
        if (!els.prompt || !els.promptCount) return;
        // The custom instruction has its own server cap (STYLE_PROMPT_MAX,
        // published as style_prompt_max). It previously read prompt_max, which
        // is the battle-prompt cap, so the client allowed 4000 while the
        // server silently kept 600.
        const max = state.limits.style_prompt_max || 600;
        const used = Array.from(els.prompt.value).length;
        els.prompt.maxLength = max;
        els.promptCount.textContent = used + ' / ' + max;
    };

    const renderTemperature = () => {
        const value = currentTemperature();
        if (els.temperatureValue) els.temperatureValue.textContent = value.toFixed(1);
        renderToggleLabel();
    };

    const setOpen = (open) => {
        state.open = open;
        if (!els.panel || !els.toggle) return;
        els.panel.hidden = !open;
        els.toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open && els.preset) els.preset.focus({ preventScroll: true });
    };

    /* Rendering ------------------------------------------------------------- */

    const renderPresets = () => {
        if (!els.preset) return;
        const current = els.preset.value || 'default';
        els.preset.replaceChildren();
        state.presets.forEach((preset) => {
            const option = document.createElement('option');
            option.value = preset.slug;
            option.textContent = preset.label;
            if (preset.prompt) option.title = preset.prompt;
            els.preset.appendChild(option);
        });
        // Keep the previous choice when the server still offers it.
        els.preset.value = state.presets.some((p) => p.slug === current) ? current : 'default';
    };

    /**
     * Fetch the server's view of what the composer supports.
     *
     * Failure is not an error worth surfacing: the composer works without the
     * style panel, so a failed request just leaves it hidden.
     */
    const load = async () => {
        try {
            const response = await fetch('api/config.php', { headers: { Accept: 'application/json' } });
            if (!response.ok) return;
            const data = await response.json();
            if (!data || data.ok !== true) return;

            if (data.limits) {
                state.limits = Object.assign(state.limits, data.limits);
            }
            state.presets = Array.isArray(data.presets) ? data.presets : [];
            if (state.presets.length === 0) return;

            renderPresets();

            if (els.temperature) {
                els.temperature.min = String(state.limits.temperature_min);
                els.temperature.max = String(state.limits.temperature_max);
                els.temperature.step = String(state.limits.temperature_step);
                els.temperature.value = String(state.limits.default_temperature);
            }
            renderTemperature();
            renderPromptCount();

            if (els.toggle) els.toggle.hidden = false;
        } catch (err) {
            /* leave the panel hidden */
        }
    };

    const init = () => {
        els.toggle = $('style-toggle');
        els.toggleLabel = $('style-toggle-label');
        els.panel = $('style-panel');
        els.preset = $('style-preset');
        els.prompt = $('style-prompt');
        els.promptCount = $('style-prompt-count');
        els.temperature = $('style-temperature');
        els.temperatureValue = $('style-temperature-value');

        if (!els.panel) return;

        if (els.toggle) {
            els.toggle.addEventListener('click', () => setOpen(!state.open));
        }
        if (els.preset) {
            els.preset.addEventListener('change', renderToggleLabel);
        }
        if (els.prompt) {
            els.prompt.addEventListener('input', () => {
                renderPromptCount();
                renderToggleLabel();
            });
        }
        if (els.temperature) {
            els.temperature.addEventListener('input', renderTemperature);
        }

        renderPromptCount();
        renderTemperature();
        load();
    };

    /**
     * The style fields to merge into a battle request.
     *
     * Only sent for the opening turn: a follow-up belongs to a battle that was
     * already created with a style, and the server keeps that battle's settings
     * for the rest of the conversation.
     */
    const payload = () => {
        const body = { temperature: currentTemperature() };
        const preset = currentPreset();
        if (preset && preset !== 'default') body.style_preset = preset;
        const prompt = currentPrompt();
        if (prompt) body.style_prompt = prompt;
        return body;
    };

    /** Called after a battle starts, so the server's resolution wins. */
    const adopt = (style) => {
        if (!style || typeof style !== 'object') return;
        if (typeof style.temperature === 'number' && els.temperature) {
            els.temperature.value = String(quantise(style.temperature));
        }
        if (typeof style.preset === 'string' && els.preset
            && state.presets.some((p) => p.slug === style.preset)) {
            els.preset.value = style.preset;
        }
        renderTemperature();
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    window.arenaStyle = { payload, adopt, load, state, setOpen };
})();
