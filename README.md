<p align="center">
  <img src="source/llmstats.png" alt="LLMStats icon" width="72">
</p>

<h1 align="center">LLMStats for Unraid</h1>

<p align="center">
  Monitor and manage local LLM servers directly on the Unraid dashboard.<br>
  Ollama · llama-server · llama-swap
</p>

<p align="center">
  <img src="llmstats_screenshot_llama-swap.png" alt="LLMStats dashboard tile showing a llama-swap server with running and stopped models" width="560">
</p>

## Supported servers

| Server | What LLMStats shows | Model actions |
| --- | --- | --- |
| [Ollama](https://ollama.com) | Available and loaded models, quantization, memory, keep-alive | Load, unload |
| [llama-server](https://github.com/ggml-org/llama.cpp) (llama.cpp) | Health, models, slot activity; in router mode also loaded, sleeping, loading and failed state per model | Load, unload (router mode) |
| [llama-swap](https://github.com/mostlygeek/llama-swap) | Running, starting and stopped models, TTL, context length, peer models, prompt processing and token generation speed | Load, unload, pause and resume |

The server type is detected automatically, or can be set manually.

## Screenshots

<p>
  <img src="llmstats_screenshot_ollama.png" align="top" alt="Ollama server with loaded and available models" width="49%">
  <img src="llmstats_screenshot_llama-server.png" align="top" alt="llama-server in router mode with loaded, sleeping and available models" width="49%">
</p>
<p>
  <img src="llmstats_screenshot_offline.png" align="top" alt="Offline server with the cause and a retry button" width="49%">
  <img src="llmstats_screenshot_collapsed.png" align="top" alt="Collapsed tile with one status chip per server" width="49%">
</p>

## Features

**Dashboard tile**

- One tab per configured server with status and loaded/total count, including offline servers.
- Status strip per server: status and version, loaded models, and memory, slots or active requests depending on the server type.
- Models grouped into loaded and available, with a state label: busy, idle, loading, starting, sleeping, stopped or failed.
- Offline servers show the cause (no connection, timeout, authentication or HTTP error) with Retry now and Open settings.
- Collapsed tile with one status chip per server.
- Follows the Unraid theme (black, white, gray, azure) and adapts to narrow tiles.

**Model rows**

- Configurable per server: quantization, memory, speed (PP / TG), context length, busy/idle state and load/unload controls.
- Up to two value fields next to the model name; fields a server type cannot report are greyed out in the settings.
- llama-swap rows add the configured TTL, the loading progress and a short token generation history.

**Actions**

- Load an available model, unload a single model, or unload all loaded models, with optional confirmation.
- llama-swap: pause and resume inference, and a link to the llama-swap web UI.

**Settings**

- Add, remove, reorder and test servers (up to 16).
- Optional API key per server, sent as a Bearer token and never shown again after saving.
- Live preview of the model row for the selected server.

## Requirements

- Unraid 6.9 or newer.
- At least one Ollama, llama-server or llama-swap instance reachable from the Unraid host.

## Installation

LLMStats is available through Unraid **Community Applications**.

For manual installation, open **Plugins > Install Plugin**, paste this URL and install:

```text
https://raw.githubusercontent.com/jo-sobo/llmstats-unraid-plugin/main/llmstats.plg
```

**Development builds** come from the `dev` branch and are meant for testing only:

```text
https://raw.githubusercontent.com/jo-sobo/llmstats-unraid-plugin/dev/llmstats.plg
```

Installing one URL over the other switches the update channel. Your settings are kept.

## Configuration

Open **Settings > User Utilities > LLMStats Settings**.

- **Automatic refresh** and **refresh interval:** how often the tile polls the servers.
- **Unload confirmation:** ask before unload, unload all, pause, and llama-swap loads.
- **Servers:** display name, URL, server type (autodetect, Ollama, llama-server or llama-swap) and an optional API key. Leave the key field empty to keep a saved key.
- **Model rows:** the fields shown for each server. The model name is always shown, busy/idle state is on by default, load/unload controls are off by default.

Click **Apply** to save. The tile picks up the changes on the next refresh.

## Server setup

LLMStats only needs each server's API to be reachable from the Unraid host. Set up containers, models, GPU access and updates with the official documentation of each server.

### Ollama

- The Ollama API must be reachable from the Unraid host, so Ollama must listen on an address outside its container, not only on loopback.
- The URL in LLMStats must match the host, port and scheme of the Ollama API (default port 11434).

References: [Ollama Docker image](https://hub.docker.com/r/ollama/ollama) · [Ollama API reference](https://docs.ollama.com/api)

### llama-server

- The llama-server API must be reachable from the Unraid host, listening on an address outside its container.
- For load and unload controls, run llama-server in router mode: no fixed model file, and a model source such as `--models-dir` or `--models-preset`.
- Single-model mode (`-m`) is monitored: the model shows as loaded with busy/idle from `/slots`, without load and unload controls.

References: [llama-server documentation](https://github.com/ggml-org/llama.cpp/tree/master/tools/server)

### llama-swap

- The llama-swap API (default port 8080) must be reachable from the Unraid host.
- If `apiKeys` is set in the llama-swap config, add one of the keys as the API key of this server.
- Load starts a model by sending a request to it through llama-swap. In a swap group this stops the other models of that group, so LLMStats asks first when unload confirmation is on.
- Speed values come from llama-swap's activity log and appear once a model has served requests.
- LLMStats only reads state while polling and never starts a model on its own.

References: [llama-swap README](https://github.com/mostlygeek/llama-swap) · [llama-swap configuration](https://github.com/mostlygeek/llama-swap/blob/main/docs/config.example.yaml)

## Known limitations

- Not every server reports the same metadata; fields a server type cannot report are unavailable for it.
- Memory is reported by Ollama only. llama-swap reads the quantization from the model name; llama-server reports neither.
- llama-server single-model mode has no model switching API, so load and unload are unavailable there.
- llama-swap does not report group membership or the remaining TTL, so LLMStats shows the configured TTL. Groups, profiles and logs are available in the llama-swap web UI.

## How it works

The tile polls a small plugin API at the configured interval. The plugin queries all configured servers in parallel from the Unraid host, detects the server type where requested, and builds one state per server with its models and metadata. Load, unload and pause are validated against the saved server list and run server-side.

## Support

Source code and issues: https://github.com/jo-sobo/llmstats-unraid-plugin/issues

## License

GPL v3. See [LICENSE](LICENSE).
