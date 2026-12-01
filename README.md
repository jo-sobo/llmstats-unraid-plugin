<h1><img src="source/llmstats.png" alt="LLMStats icon" width="42"> LLMStats for Unraid</h1>

LLMStats adds a compact dashboard widget that monitors locally hosted LLM servers. It shows server status, available and loaded models, supported model stats, and busy/idle state directly on the Unraid Dashboard, and can optionally show load/unload controls for server modes that support them.

Supported server types:

- [Ollama](https://ollama.com)
- [llama-server](https://github.com/ggml-org/llama.cpp) (llama.cpp), with monitoring in single-model mode and full model management in router mode
- [llama-swap](https://github.com/mostlygeek/llama-swap), including running/starting/stopped state, TTL, peer models, prompt processing and token generation speed, and pause/resume

## Screenshots

<p>
  <img src="llmstats_screenshot_ollama.png" alt="Ollama models in the LLMStats dashboard widget" width="48%">
  <img src="llmstats_screenshot_llama-server.png" alt="llama-server router models in the LLMStats dashboard widget" width="48%">
</p>
<p>
  <img src="llmstats_screenshot_offline.png" alt="Offline server state in the LLMStats dashboard widget" width="48%">
</p>

## Features

- Dashboard tile with one tab per configured server, including offline servers.
- Green status glow for online servers, red for offline, orange marker for the selected tab.
- Server status card per tab: connection status, server type, model counts, slot activity, and router mode.
- Server switcher with status and loaded/total counts, a status strip per server, and models grouped into loaded and available.
- Model rows with configurable fields per server: quantization, memory, speed (PP / TG), context length, busy/idle state, and optional load/unload controls. Up to two value fields are shown next to the model name; unsupported fields are greyed out per server type.
- llama-swap: pause and resume inference, link to the llama-swap web UI, TTL per running model, and a short TG history per model.
- Optional API key per server, sent as a Bearer token.
- Load unloaded models where supported, unload a single model, or unload all loaded models with optional confirmation.
- Server type autodetection with manual fallback.
- Collapsed dashboard state with compact server status chips.
- Configurable refresh interval.
- Light and dark theme support.
- Settings page with server management (add, remove, reorder, test) and setup guidance.

## Requirements

- Unraid 6.9 or newer.
- At least one Ollama, llama-server or llama-swap instance reachable from the Unraid host.
- Servers that require authentication need an API key in the server settings (sent as `Authorization: Bearer`).

## Installation

LLMStats is available through Unraid Community Applications.

For manual installation:

1. Open the Unraid web interface.
2. Go to **Plugins**.
3. Click **Install Plugin**.
4. Paste this URL and install:

   ```text
   https://raw.githubusercontent.com/jo-sobo/llmstats-unraid-plugin/main/llmstats.plg
   ```

## Configuration

Open **Settings > User Utilities > LLMStats Settings** in the Unraid web interface.

Available settings:

- **Automatic refresh:** Enable or disable dashboard updates.
- **Refresh interval:** Set how often the widget polls the configured servers.
- **Unload confirmation:** Require a confirmation dialog before unload actions.
- **Server configuration:** Add, remove, reorder, and test servers. Each server has a display name, URL, server type (autodetect, Ollama, llama-server, or llama-swap), and an optional API key. A saved key is never shown again; leave the field empty to keep it.
- **Model display:** Choose per server which supported fields appear on model rows. The model name is always shown. Busy/idle state is selected by default; load/unload controls are optional and off by default. Memory is Ollama-only, speed and context length are llama-swap-only, quantization is available for Ollama and llama-swap (llama-swap reads it from the model name).

Click **Apply** to save changes. The dashboard widget updates on the next refresh.

## Server Setup

LLMStats only needs the server API to be reachable from the Unraid host. Configure the actual container, models, GPU access, storage, and updates through the official server docs.

### Ollama

Required for LLMStats:

- The Ollama API must be reachable from the Unraid host.
- Ollama must listen on an address reachable from outside its container, not only on container-local loopback.
- The URL saved in LLMStats must exactly match the host, port, and scheme that reach your Ollama API.

Official references:

- [Ollama Docker image](https://hub.docker.com/r/ollama/ollama)
- [Ollama API reference](https://docs.ollama.com/api)

### llama-server

Required for LLMStats:

- The llama-server API must be reachable from the Unraid host.
- llama-server must listen on an address reachable from outside its container, not only on container-local loopback.
- The URL saved in LLMStats must exactly match the host, port, and scheme that reach your llama-server API.
- For model load and unload controls, run llama-server in router mode: do not pass one fixed model file, and provide a model source such as `--models-dir` or `--models-preset`.
- Single-model mode can still show the loaded model, but load and unload controls are unavailable.

Official references:

- [llama-server documentation](https://github.com/ggml-org/llama.cpp/tree/master/tools/server)
- [llama-server README](https://github.com/ggml-org/llama.cpp/blob/master/tools/server/README.md)

### llama-swap

Required for LLMStats:

- The llama-swap API (default port 8080) must be reachable from the Unraid host.
- If `apiKeys` is set in the llama-swap config, add one of the keys as the API key of this server in LLMStats.
- Load starts a model by sending a request to it through llama-swap. In a swap group this stops the other models of that group, so LLMStats asks for confirmation when unload confirmation is enabled.
- Speed values come from llama-swap's activity log and appear after a model has served requests.

LLMStats only reads state from llama-swap and never starts a model on its own while polling.

Official references:

- [llama-swap README](https://github.com/mostlygeek/llama-swap)
- [llama-swap configuration](https://github.com/mostlygeek/llama-swap/blob/main/docs/config.example.yaml)

## Known Limitations

- Not every server exposes the same metadata; unsupported values are unavailable for that server type.
- Runtime memory usage is an Ollama-only model stat. Quantization is available for Ollama and llama-swap; llama-server does not expose either.
- llama-swap does not report group membership or the remaining TTL time, so LLMStats shows the configured TTL only. Remaining time, groups and profiles are visible in the llama-swap web UI.
- llama-server single-model mode reports the fixed `-m` model as already loaded, and can show busy/idle slot activity when the `/slots` endpoint is available. Because llama-server has no model switching API in this mode, load and unload controls are unavailable.
- llama-server router mode is required for load/unload controls and per-model loaded, sleeping, loading, or failed state. The load/unload field is greyed out for llama-server instances that are not detected as router mode.

## How It Works

The dashboard widget polls a local plugin API at the configured refresh interval. The plugin probes all configured servers in parallel from the Unraid host, autodetects the server type where requested, and assembles a per-server state with models, metadata, and load state. Load and unload actions are validated against the saved server list and executed server-side.

## Support

Source code and issue tracking are on GitHub:

https://github.com/jo-sobo/llmstats-unraid-plugin/issues


## Donation

If LLMStats is useful to you, donations are welcome:

https://coff.ee/magnum.308

## License

This project is licensed under the GPL v3. See [LICENSE](LICENSE) for details.
