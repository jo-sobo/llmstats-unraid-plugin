### 2026.12.01
- Added llama-swap as a server type, with autodetection, running/starting/stopping/stopped state, configured TTL, peer models, load/unload and pause/resume.
- Added speed (PP / TG) and context length model fields for llama-swap.
- Added an optional API key per server, sent as a Bearer token.
- Redesigned the dashboard tile: server switcher, status strip, grouped model rows, state labels and clearer load/unload buttons.
- Offline servers now show the cause with Retry now and Open settings buttons.
- Fixed timeouts being reported as generic connection errors.
- Rebuilt the settings page in Unraid's native layout: section title bars, label rows with inline help, a server table and Unraid checkboxes.
- Packages now use Slackware naming, so updates replace the previous package instead of leaving a stale package record behind.
- Fixed updates being skipped when two builds were published on the same day (for example a dev build followed by a release).

### 2026.06.23
- Model card border is now yellow for loading models and light blue for sleeping models.

### 2026.06.16
- Simplified config loading to rely on Unraid's `parse_plugin_cfg()`, which already overlays the user config onto `default.cfg`; `default.cfg` is now the single source of truth for defaults (no behavior change).

### 2026.06.13
- Fixed llama-server single-model mode detection when `/models` returns a top-level model list without router state; fixed `-m` models now show as loaded/idle instead of offering a load action.
- Clarified that llama-server single-model mode is supported for monitoring, while load/unload controls require router mode.
- Added a default-off "Load/unload controls" model card field. Unsupported server modes grey it out, hide per-model action space, and hide the unload-all control.
- Fixed the settings preview so it only renders fields that are both selected and supported.

### 2026.06.11
- Initial LLMStats release.
- Dashboard tile with one tab per configured server, online/offline status glow, and a server status card per tab.
- Model cards with configurable fields: quantization, memory, and busy/idle state.
- Ollama support: server status, available models, running models, metadata, memory usage, and model load/unload.
- llama-server support: health, model listing, router mode model state, slot busy/idle activity, and router mode model load/unload.
- Server type autodetection with manual fallback.
- Load unloaded models where supported, unload single model, and unload all loaded models with optional confirmation.
- Collapsed dashboard state with compact server status chips.
- Settings page with server management (add, remove, reorder, test), per-server model display fields, and setup guidance for both server types.
- Light and dark theme support.
