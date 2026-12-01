<?php
require_once '/usr/local/emhttp/plugins/dynamix/include/Helpers.php';
require_once '/usr/local/emhttp/plugins/llmstats/llmstats_common.php';

function llmstats_http_multi($requests, $connect_timeout = 2, $timeout = 5)
{
    $results = [];
    foreach ($requests as $key => $request) {
        $results[$key] = ['code' => 0, 'body' => '', 'errno' => 0, 'error' => ''];
    }

    if (empty($requests) || !function_exists('curl_multi_init')) {
        return $results;
    }

    $multi = curl_multi_init();
    $handles = [];
    $streams = [];

    foreach ($requests as $key => $request) {
        $url = is_array($request) ? (string)($request['url'] ?? '') : (string)$request;
        if ($url === '') {
            continue;
        }

        $handle = curl_init();
        $headers = ['Accept: application/json'];
        curl_setopt_array($handle, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $connect_timeout,
            CURLOPT_TIMEOUT => is_array($request) && isset($request['timeout']) ? (int)$request['timeout'] : $timeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'llmstats-unraid-plugin'
        ]);

        if (is_array($request) && ($request['method'] ?? 'GET') === 'POST') {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($handle, CURLOPT_POST, true);
            curl_setopt($handle, CURLOPT_POSTFIELDS, (string)($request['body'] ?? ''));
        }
        if (is_array($request) && is_array($request['headers'] ?? null)) {
            $headers = array_merge($headers, $request['headers']);
        }
        if (is_array($request) && isset($request['sse_until'])) {
            // Event streams never end on their own: keep reading until the
            // wanted frame is complete, then abort the transfer.
            $headers[0] = 'Accept: text/event-stream';
            $streams[$key] = ['body' => '', 'done' => false, 'marker' => 'data:{"type":"' . $request['sse_until'] . '"'];
            curl_setopt($handle, CURLOPT_WRITEFUNCTION, function($ch, $chunk) use (&$streams, $key) {
                $streams[$key]['body'] .= $chunk;
                $pos = strpos($streams[$key]['body'], $streams[$key]['marker']);
                if ($pos !== false && strpos($streams[$key]['body'], "\n\n", $pos) !== false) {
                    $streams[$key]['done'] = true;
                    return 0;
                }
                return strlen($chunk);
            });
        }
        curl_setopt($handle, CURLOPT_HTTPHEADER, $headers);

        curl_multi_add_handle($multi, $handle);
        $handles[$key] = $handle;
    }

    $active = null;
    do {
        $status = curl_multi_exec($multi, $active);
        if ($active && curl_multi_select($multi, 0.2) === -1) {
            // select() can fail spuriously; back off briefly instead of spinning.
            usleep(10000);
        }
    } while ($active && $status === CURLM_OK);

    // curl_errno() stays 0 for multi handles; the per-transfer result only
    // comes from curl_multi_info_read().
    $errnos = [];
    while (($info = curl_multi_info_read($multi)) !== false) {
        foreach ($handles as $key => $handle) {
            if ($handle === $info['handle']) {
                $errnos[$key] = (int)$info['result'];
            }
        }
    }

    foreach ($handles as $key => $handle) {
        $body = isset($streams[$key]) ? $streams[$key]['body'] : curl_multi_getcontent($handle);
        $errno = $errnos[$key] ?? (int)curl_errno($handle);
        $results[$key] = [
            'code' => (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
            'body' => is_string($body) ? $body : '',
            'errno' => $errno,
            'error' => $errno !== 0 ? (string)curl_strerror($errno) : ''
        ];
        if (!empty($streams[$key]['done'])) {
            $results[$key]['errno'] = 0;
            $results[$key]['error'] = '';
        }
        curl_multi_remove_handle($multi, $handle);
        curl_close($handle);
    }
    curl_multi_close($multi);

    return $results;
}

function llmstats_http_json($result)
{
    if (!is_array($result) || ($result['code'] ?? 0) < 200 || ($result['code'] ?? 0) >= 300) {
        return null;
    }

    return llmstats_json_body($result);
}

function llmstats_json_body($result)
{
    if (!is_array($result)) {
        return null;
    }

    $decoded = json_decode((string)($result['body'] ?? ''), true);
    return is_array($decoded) ? $decoded : null;
}

function llmstats_server_request($server, $path, $extra = [])
{
    $request = ['url' => rtrim((string)$server['url'], '/') . $path];
    $key = (string)($server['apiKey'] ?? '');
    if ($key !== '') {
        $request['headers'] = ['Authorization: Bearer ' . $key];
    }

    return array_merge($request, $extra);
}

function llmstats_url_path_segments($name)
{
    return implode('/', array_map('rawurlencode', explode('/', (string)$name)));
}

function llmstats_server_probe_requests($server)
{
    $type = $server['type'];
    $paths = [];

    if ($type === 'auto' || $type === 'ollama' || $type === 'llama-swap') {
        $paths['api_version'] = '/api/version';
    }
    if ($type === 'auto' || $type === 'ollama') {
        $paths['ollama_tags'] = '/api/tags';
        $paths['ollama_ps'] = '/api/ps';
    }
    if ($type === 'auto' || $type === 'llama-server' || $type === 'llama-swap') {
        $paths['llama_v1_models'] = '/v1/models';
    }
    if ($type === 'auto' || $type === 'llama-server') {
        $paths['llama_health'] = '/health';
        // autoload=false: llama-swap must never start a model for a probe.
        $paths['llama_props'] = '/props?autoload=false';
        $paths['llama_models'] = '/models';
        $paths['llama_slots'] = '/slots';
    }
    if ($type === 'auto' || $type === 'llama-swap') {
        $paths['swap_running'] = '/running';
        if (in_array('speed', $server['fields'] ?? [], true)) {
            $paths['swap_activity'] = '/api/metrics/activity?limit=100&sort=id&order=desc';
        }
    }

    $requests = [];
    foreach ($paths as $key => $path) {
        $requests[$key] = llmstats_server_request($server, $path);
    }
    if ($type === 'auto' || $type === 'llama-swap') {
        // inflight is the last frame of the initial snapshot.
        $requests['swap_events'] = llmstats_server_request($server, '/api/events', ['sse_until' => 'inflight', 'timeout' => 3]);
    }

    return $requests;
}

function llmstats_is_llama_swap($results)
{
    $running = llmstats_http_json($results['swap_running'] ?? null);
    if (is_array($running) && is_array($running['running'] ?? null)) {
        return true;
    }

    // With apiKeys set, llama-swap answers 401 with its own error envelope.
    foreach (['swap_running', 'api_version'] as $key) {
        $code = (int)($results[$key]['code'] ?? 0);
        if (($code === 401 || $code === 403) && strpos((string)($results[$key]['body'] ?? ''), '"src":"llama-swap"') !== false) {
            return true;
        }
    }

    $version = llmstats_http_json($results['api_version'] ?? null);
    return is_array($version) && isset($version['commit'], $version['build_date']);
}

function llmstats_detect_server_type($results)
{
    // llama-swap also answers /api/version and /health, so check it first.
    if (llmstats_is_llama_swap($results)) {
        return 'llama-swap';
    }

    $version = llmstats_http_json($results['api_version'] ?? null);
    if (is_array($version) && isset($version['version'])) {
        return 'ollama';
    }

    if ((($results['llama_health']['code'] ?? 0) === 200) || (($results['llama_props']['code'] ?? 0) === 200)) {
        return 'llama-server';
    }

    return '';
}

function llmstats_type_label($type)
{
    $labels = ['ollama' => 'Ollama', 'llama-server' => 'llama-server', 'llama-swap' => 'llama-swap'];

    return $labels[$type] ?? 'Unknown';
}

function llmstats_known_type($type)
{
    return in_array($type, ['ollama', 'llama-server', 'llama-swap'], true);
}

function llmstats_classify_failure($results, $keys)
{
    $has_timeout = false;
    $http_code = 0;

    foreach ($keys as $key) {
        $result = $results[$key] ?? null;
        if (!is_array($result)) {
            continue;
        }
        if (($result['errno'] ?? 0) === 28) {
            $has_timeout = true;
        }
        $code = (int)($result['code'] ?? 0);
        if ($code >= 400 && ($http_code === 0 || $code === 401 || $code === 403)) {
            $http_code = $code;
        }
    }

    if ($http_code === 401 || $http_code === 403) {
        return ['status' => 'auth', 'label' => 'Auth error', 'error' => 'HTTP ' . $http_code];
    }
    if ($http_code >= 400) {
        return ['status' => 'error', 'label' => 'Error', 'error' => 'HTTP ' . $http_code];
    }
    if ($has_timeout) {
        return ['status' => 'timeout', 'label' => 'Timeout', 'error' => 'Timeout'];
    }

    return ['status' => 'offline', 'label' => 'Offline', 'error' => 'No connection'];
}

function llmstats_format_expires_at($expires_at)
{
    $expires_at = (string)$expires_at;
    if ($expires_at === '') {
        return 'Unknown';
    }

    $timestamp = strtotime($expires_at);
    if ($timestamp === false || $timestamp < 946684800) {
        return 'Never';
    }
    if ($timestamp > time() + 5 * 365 * 86400) {
        return 'Never';
    }

    // Include the date once the expiry is no longer today; a bare clock time
    // would be misleading for long keep-alive values.
    if (date('Y-m-d', $timestamp) !== date('Y-m-d')) {
        return date('M j H:i', $timestamp);
    }

    return date('H:i:s', $timestamp);
}

function llmstats_new_model_entry($name, $type_label)
{
    return [
        'name' => (string)$name,
        'loaded' => false,
        'state' => 'available',
        'stateLabel' => 'Available',
        'sub' => 'available',
        'canUnload' => false,
        'canLoad' => false,
        'loadUnavailableReason' => 'Loading is not supported for this server mode.',
        'meta' => ['text' => '', 'chips' => []],
        'props' => [
            'server' => $type_label,
            'quant' => 'Unavailable',
            'memory' => 'Unavailable',
            'unload' => 'Not loaded',
            'state' => 'Available'
        ]
    ];
}

function llmstats_set_model_state(&$model, $state_key)
{
    $states = [
        'loaded' => ['state' => 'loaded', 'label' => 'Loaded', 'sub' => 'loaded'],
        'idle' => ['state' => 'loaded', 'label' => 'Idle', 'sub' => 'loaded · idle'],
        'busy' => ['state' => 'busy', 'label' => 'Busy', 'sub' => 'loaded · busy'],
        'sleeping' => ['state' => 'sleeping', 'label' => 'Sleeping', 'sub' => 'sleeping'],
        'loading' => ['state' => 'loading', 'label' => 'Loading', 'sub' => 'loading'],
        'starting' => ['state' => 'loading', 'label' => 'Starting', 'sub' => 'starting'],
        'stopping' => ['state' => 'loading', 'label' => 'Stopping', 'sub' => 'stopping'],
        'failed' => ['state' => 'failed', 'label' => 'Failed', 'sub' => 'failed'],
        'remote' => ['state' => 'remote', 'label' => 'Remote', 'sub' => 'peer']
    ];
    $entry = $states[$state_key];

    $model['state'] = $entry['state'];
    $model['stateLabel'] = $entry['label'];
    $model['sub'] = $entry['sub'];
    $model['props']['state'] = $entry['label'];
}

function llmstats_mark_model_loaded(&$model, $can_unload, $unload_value)
{
    $model['loaded'] = true;
    $model['canUnload'] = $can_unload;
    $model['loadUnavailableReason'] = 'Model is already loaded.';
    $model['props']['unload'] = $unload_value;
}

function llmstats_ollama_quant($entry, $name)
{
    $quant = (string)($entry['details']['quantization_level'] ?? '');
    return $quant !== '' ? $quant : llmstats_parse_quant_from_name($name);
}

function llmstats_apply_ollama_running(&$model, $run)
{
    llmstats_set_model_state($model, 'loaded');
    llmstats_mark_model_loaded($model, true, llmstats_format_expires_at($run['expires_at'] ?? ''));

    $bytes = (float)($run['size'] ?? 0) > 0 ? (float)$run['size'] : (float)($run['size_vram'] ?? 0);
    $memory = llmstats_format_bytes($bytes);
    if ($memory !== '') {
        $model['props']['memory'] = $memory;
        $model['memoryBytes'] = $bytes;
    }

    $expires = $model['props']['unload'];
    if ($expires === 'Never') {
        $model['meta']['text'] = 'kept loaded';
    } elseif ($expires !== 'Unknown') {
        $model['meta']['text'] = 'keep-alive until ' . $expires;
    }
}

function llmstats_build_ollama_models($results)
{
    $tags = llmstats_http_json($results['ollama_tags'] ?? null);
    $ps = llmstats_http_json($results['ollama_ps'] ?? null);

    $running = [];
    if (is_array($ps['models'] ?? null)) {
        foreach ($ps['models'] as $entry) {
            $name = (string)($entry['name'] ?? ($entry['model'] ?? ''));
            if ($name !== '') {
                $running[$name] = $entry;
            }
        }
    }

    $models = [];
    $seen = [];
    $available = is_array($tags['models'] ?? null) ? $tags['models'] : [];

    foreach ($available as $entry) {
        $name = (string)($entry['name'] ?? ($entry['model'] ?? ''));
        if ($name === '' || isset($seen[$name])) {
            continue;
        }
        $seen[$name] = true;

        $model = llmstats_new_model_entry($name, 'Ollama');

        $quant = llmstats_ollama_quant($entry, $name);
        if ($quant !== '') {
            $model['props']['quant'] = $quant;
        }

        if (isset($running[$name])) {
            llmstats_apply_ollama_running($model, $running[$name]);
        } else {
            $model['canLoad'] = true;
            $model['loadUnavailableReason'] = '';
        }

        $models[] = $model;
    }

    foreach ($running as $name => $run) {
        if (isset($seen[$name])) {
            continue;
        }
        $model = llmstats_new_model_entry($name, 'Ollama');
        $quant = llmstats_ollama_quant($run, $name);
        if ($quant !== '') {
            $model['props']['quant'] = $quant;
        }
        llmstats_apply_ollama_running($model, $run);
        $models[] = $model;
    }

    return $models;
}

function llmstats_llama_model_id($entry)
{
    if (!is_array($entry)) {
        return '';
    }

    foreach (['id', 'model', 'name', 'path'] as $key) {
        if (isset($entry[$key]) && is_string($entry[$key]) && $entry[$key] !== '') {
            return $entry[$key];
        }
    }

    return '';
}

function llmstats_llama_model_state($entry)
{
    $status = $entry['status'] ?? ($entry['state'] ?? null);
    if (is_array($status)) {
        $failed = !empty($status['failed']);
        $status = strtolower((string)($status['value'] ?? ($status['state'] ?? ($status['status'] ?? ''))));
        if ($status === 'unloaded') {
            return 'available';
        }
        if ($failed) {
            return 'failed';
        }
    }
    $status = strtolower((string)$status);

    // Status values reported by llama-server router mode /models responses.
    if (in_array($status, ['loaded', 'ready', 'running'], true)) {
        return 'loaded';
    }
    if (in_array($status, ['sleeping', 'standby'], true)) {
        return 'sleeping';
    }
    if (in_array($status, ['loading', 'starting', 'spawning'], true)) {
        return 'loading';
    }
    if (in_array($status, ['failed', 'error'], true)) {
        return 'failed';
    }

    return 'available';
}

function llmstats_llama_entry_has_model_path($entry)
{
    if (!is_array($entry)) {
        return false;
    }

    foreach (['model', 'path', 'model_path', 'filename'] as $key) {
        if (isset($entry[$key]) && is_string($entry[$key]) && $entry[$key] !== '') {
            return true;
        }
    }

    $status = $entry['status'] ?? null;
    if (is_array($status)) {
        $args = $status['args'] ?? null;
        if (is_array($args)) {
            foreach ($args as $index => $arg) {
                if ($arg === '--model' && isset($args[$index + 1]) && (string)$args[$index + 1] !== '') {
                    return true;
                }
            }
        }

        $preset = (string)($status['preset'] ?? '');
        if ($preset !== '' && preg_match('/^model\s*=/m', $preset) === 1) {
            return true;
        }
    }

    return false;
}

function llmstats_llama_entry_is_placeholder($entry, $id)
{
    return strtolower((string)$id) === 'default' && !llmstats_llama_entry_has_model_path($entry);
}

function llmstats_llama_entry_has_state($entry)
{
    return is_array($entry) && (isset($entry['status']) || isset($entry['state']));
}

function llmstats_llama_entry_list($json)
{
    if (!is_array($json)) {
        return [];
    }
    if (is_array($json['data'] ?? null)) {
        return $json['data'];
    }
    if (is_array($json['models'] ?? null)) {
        return $json['models'];
    }

    return llmstats_array_is_list($json) ? $json : [];
}

function llmstats_llama_is_router($json)
{
    if (!is_array($json)) {
        return false;
    }

    // Single-model builds may alias /models to the OpenAI-style /v1/models
    // list, including a top-level models array. Treat it as router mode only
    // when the entries expose per-model load state.
    foreach (llmstats_llama_entry_list($json) as $entry) {
        if (llmstats_llama_entry_has_state($entry)) {
            return true;
        }
    }

    return false;
}

function llmstats_build_llama_models($results, $is_router, $slots_busy, $slots_total)
{
    $v1 = llmstats_http_json($results['llama_v1_models'] ?? null);
    $router = $is_router ? llmstats_http_json($results['llama_models'] ?? null) : null;

    $states = [];
    foreach (llmstats_llama_entry_list($v1) as $entry) {
        $id = llmstats_llama_model_id($entry);
        if ($id !== '' && !llmstats_llama_entry_is_placeholder($entry, $id)) {
            $states[$id] = $is_router ? 'available' : 'loaded';
        }
    }
    foreach (llmstats_llama_entry_list($router) as $entry) {
        $id = llmstats_llama_model_id($entry);
        if ($id !== '' && !llmstats_llama_entry_is_placeholder($entry, $id)) {
            $states[$id] = llmstats_llama_model_state($entry);
        }
    }

    $loaded_count = 0;
    foreach ($states as $state) {
        if ($state === 'loaded' || $state === 'sleeping') {
            $loaded_count++;
        }
    }

    $models = [];
    foreach ($states as $id => $state) {
        $model = llmstats_new_model_entry($id, 'llama-server');

        if ($state === 'loaded' || $state === 'sleeping') {
            llmstats_mark_model_loaded($model, $is_router, $is_router ? 'Can unload' : 'Unavailable');

            // Slot activity can only be mapped to a model when one model is loaded.
            $knows_activity = $slots_total > 0 && $loaded_count === 1;
            if ($state === 'sleeping') {
                llmstats_set_model_state($model, 'sleeping');
            } elseif ($knows_activity && $slots_busy > 0) {
                llmstats_set_model_state($model, 'busy');
            } elseif ($knows_activity) {
                llmstats_set_model_state($model, 'idle');
            } else {
                llmstats_set_model_state($model, 'loaded');
            }
        } elseif ($state === 'loading') {
            llmstats_set_model_state($model, 'loading');
            $model['loadUnavailableReason'] = 'Model is already loading.';
            $model['props']['unload'] = 'Unavailable';
        } elseif ($state === 'failed') {
            llmstats_set_model_state($model, 'failed');
            $model['canLoad'] = $is_router;
            $model['loadUnavailableReason'] = $is_router ? '' : 'Loading requires llama-server router mode.';
        } elseif ($is_router) {
            $model['canLoad'] = true;
            $model['loadUnavailableReason'] = '';
        } else {
            $model['loadUnavailableReason'] = 'Loading requires llama-server router mode.';
        }

        $models[] = $model;
    }

    return $models;
}

function llmstats_parse_llama_slots($results)
{
    $slots = llmstats_http_json($results['llama_slots'] ?? null);
    if (is_array($slots['slots'] ?? null)) {
        $slots = $slots['slots'];
    } elseif (is_array($slots['data'] ?? null)) {
        $slots = $slots['data'];
    }
    if (!llmstats_array_is_list($slots)) {
        return ['total' => 0, 'busy' => 0];
    }

    $total = 0;
    $busy = 0;
    foreach ($slots as $slot) {
        if (!is_array($slot)) {
            continue;
        }
        $total++;
        $state = strtolower((string)($slot['state'] ?? ($slot['status'] ?? '')));
        // llama.cpp reports id_task = -1 for idle slots, so a plain truthiness
        // check would count idle slots as busy.
        $task_id = $slot['id_task'] ?? null;
        $has_task = is_numeric($task_id) && (int)$task_id >= 0;
        if (!empty($slot['is_processing']) || $has_task || in_array($state, ['busy', 'processing', 'running'], true)) {
            $busy++;
        }
    }

    return ['total' => $total, 'busy' => $busy];
}

function llmstats_sse_frames($result)
{
    $frames = [];
    if (!is_array($result) || ($result['code'] ?? 0) !== 200) {
        return $frames;
    }

    foreach (preg_split('/\r?\n/', (string)($result['body'] ?? '')) as $line) {
        if (strpos($line, 'data:') !== 0) {
            continue;
        }
        $envelope = json_decode(substr($line, 5), true);
        if (!is_array($envelope) || !isset($envelope['type']) || !is_string($envelope['data'] ?? null)) {
            continue;
        }
        // llama-swap wraps each payload as a JSON string inside the envelope.
        $data = json_decode($envelope['data'], true);
        if (is_array($data)) {
            $frames[(string)$envelope['type']] = $data;
        }
    }

    return $frames;
}

function llmstats_format_ttl($ttl)
{
    if (!is_numeric($ttl) || (int)$ttl < 0) {
        return '';
    }
    $ttl = (int)$ttl;
    if ($ttl === 0) {
        return 'no TTL';
    }
    if ($ttl % 3600 === 0) {
        return 'TTL ' . ($ttl / 3600) . 'h';
    }
    if ($ttl % 60 === 0) {
        return 'TTL ' . ($ttl / 60) . 'm';
    }

    return 'TTL ' . $ttl . 's';
}

function llmstats_format_context($tokens)
{
    $tokens = is_numeric($tokens) ? (int)$tokens : 0;
    if ($tokens <= 0) {
        return 'Unavailable';
    }

    return $tokens >= 1024 ? round($tokens / 1024) . 'K' : (string)$tokens;
}

function llmstats_format_rate($rate)
{
    if ($rate === null) {
        return '–';
    }

    return $rate >= 100 ? number_format($rate, 0) : number_format($rate, 1);
}

function llmstats_average($values)
{
    return empty($values) ? null : array_sum($values) / count($values);
}

function llmstats_swap_speeds($results)
{
    $json = llmstats_http_json($results['swap_activity'] ?? null);
    $rows = is_array($json['data'] ?? null) ? $json['data'] : [];

    // Rows are newest first; -1 means the upstream did not report a value.
    $by_model = [];
    foreach ($rows as $row) {
        $model = is_array($row) ? (string)($row['model'] ?? '') : '';
        if ($model === '') {
            continue;
        }
        $tokens = is_array($row['tokens'] ?? null) ? $row['tokens'] : [];
        $pp = (float)($tokens['prompt_per_second'] ?? -1);
        $tg = (float)($tokens['tokens_per_second'] ?? -1);
        $entry = $by_model[$model] ?? ['pp' => [], 'tg' => [], 'history' => []];
        if ($pp > 0 && count($entry['pp']) < 5) {
            $entry['pp'][] = $pp;
        }
        if ($tg > 0 && count($entry['tg']) < 5) {
            $entry['tg'][] = $tg;
        }
        if (count($entry['history']) < 12) {
            $entry['history'][] = $tg > 0 ? round($tg, 1) : null;
        }
        $by_model[$model] = $entry;
    }

    $speeds = [];
    foreach ($by_model as $model => $entry) {
        $speeds[$model] = [
            'pp' => llmstats_format_rate(llmstats_average($entry['pp'])),
            'tg' => llmstats_format_rate(llmstats_average($entry['tg'])),
            'history' => array_reverse($entry['history'])
        ];
    }

    return $speeds;
}

function llmstats_swap_model_entries($results, $frames)
{
    $running = llmstats_http_json($results['swap_running'] ?? null);
    $running_by_id = [];
    foreach ((is_array($running['running'] ?? null) ? $running['running'] : []) as $entry) {
        $id = is_array($entry) ? (string)($entry['model'] ?? '') : '';
        if ($id !== '') {
            // Only state and ttl are kept; cmd may contain secrets.
            $running_by_id[$id] = ['state' => (string)($entry['state'] ?? ''), 'ttl' => $entry['ttl'] ?? null];
        }
    }

    $entries = [];
    $status = $frames['modelStatus'] ?? null;
    if (llmstats_array_is_list($status)) {
        foreach ($status as $entry) {
            $id = is_array($entry) ? (string)($entry['id'] ?? '') : '';
            if ($id === '') {
                continue;
            }
            $peer = (string)($entry['peerID'] ?? '');
            $state = $peer !== '' ? 'remote' : strtolower((string)($entry['state'] ?? 'stopped'));
            if (!empty($entry['unlisted']) && in_array($state, ['stopped', 'shutdown'], true)) {
                continue;
            }
            $entries[$id] = [
                'state' => $state,
                'peer' => $peer,
                'context' => $entry['context_length'] ?? 0,
                'progress' => $entry['loadingProgress'] ?? null
            ];
        }
    } else {
        // Older llama-swap without /api/events: listing plus /running.
        $v1 = llmstats_http_json($results['llama_v1_models'] ?? null);
        foreach (llmstats_llama_entry_list($v1) as $entry) {
            $id = llmstats_llama_model_id($entry);
            $meta = is_array($entry['meta']['llamaswap'] ?? null) ? $entry['meta']['llamaswap'] : [];
            $kind = (string)($meta['type'] ?? 'model');
            if ($id === '' || in_array($kind, ['alias', 'selector', 'profile'], true)) {
                continue;
            }
            $peer = $kind === 'peer' ? (string)($meta['peerID'] ?? 'peer') : '';
            $entries[$id] = [
                'state' => $peer !== '' ? 'remote' : 'stopped',
                'peer' => $peer,
                'context' => $entry['context_length'] ?? 0,
                'progress' => null
            ];
        }
        foreach ($running_by_id as $id => $run) {
            $entries[$id] = ($entries[$id] ?? ['peer' => '', 'context' => 0, 'progress' => null]);
            $entries[$id]['state'] = strtolower($run['state']);
        }
    }

    foreach ($entries as $id => $entry) {
        $entries[$id]['ttl'] = $running_by_id[$id]['ttl'] ?? null;
    }

    return $entries;
}

function llmstats_build_swap_models($results, $frames, $paused)
{
    $busy = [];
    $inflight = $frames['inflight']['requests'] ?? [];
    foreach (is_array($inflight) ? $inflight : [] as $request) {
        $model = is_array($request) ? (string)($request['model'] ?? '') : '';
        if ($model !== '') {
            $busy[$model] = ($busy[$model] ?? 0) + 1;
        }
    }

    $speeds = llmstats_swap_speeds($results);
    $models = [];
    foreach (llmstats_swap_model_entries($results, $frames) as $id => $entry) {
        $model = llmstats_new_model_entry($id, 'llama-swap');
        $quant = llmstats_parse_quant_from_name($id);
        if ($quant !== '') {
            $model['props']['quant'] = $quant;
        }
        $model['props']['context'] = llmstats_format_context($entry['context']);
        $speed = $speeds[$id] ?? null;
        $model['props']['speed'] = ['pp' => $speed['pp'] ?? '–', 'tg' => $speed['tg'] ?? '–'];
        $model['spark'] = $speed['history'] ?? [];

        $state = $entry['state'];
        if ($state === 'ready') {
            llmstats_mark_model_loaded($model, true, 'Can unload');
            llmstats_set_model_state($model, !empty($busy[$id]) ? 'busy' : 'idle');
        } elseif ($state === 'starting' || $state === 'stopping') {
            llmstats_set_model_state($model, $state);
            $model['loadUnavailableReason'] = $state === 'starting' ? 'Model is already starting.' : 'Model is stopping.';
            $model['props']['unload'] = 'Unavailable';
            if ($state === 'starting' && is_numeric($entry['progress'])) {
                $model['meta']['text'] = 'loading ' . round((float)$entry['progress'] * 100) . ' %';
            }
        } elseif ($state === 'remote') {
            llmstats_set_model_state($model, 'remote');
            $model['meta']['text'] = 'peer · ' . $entry['peer'];
            $model['loadUnavailableReason'] = 'Peer models are managed on the peer.';
        } elseif ($state === 'shutdown') {
            llmstats_set_model_state($model, 'failed');
            $model['loadUnavailableReason'] = 'llama-swap shut this model down.';
        } else {
            $model['state'] = 'available';
            $model['stateLabel'] = 'Stopped';
            $model['props']['state'] = 'Stopped';
            $model['canLoad'] = !$paused;
            $model['loadUnavailableReason'] = $paused ? 'Inference is paused.' : '';
        }

        $ttl = llmstats_format_ttl($entry['ttl']);
        if ($ttl !== '' && in_array($state, ['ready', 'starting'], true)) {
            $model['meta']['chips'][] = $ttl;
        }

        $models[] = $model;
    }

    return $models;
}

function llmstats_sort_models($models)
{
    usort($models, function($left, $right) {
        $left_loaded = !empty($left['loaded']) ? 1 : 0;
        $right_loaded = !empty($right['loaded']) ? 1 : 0;
        if ($left_loaded !== $right_loaded) {
            return $right_loaded - $left_loaded;
        }

        return strcasecmp((string)($left['name'] ?? ''), (string)($right['name'] ?? ''));
    });

    return $models;
}

function llmstats_host_label($url)
{
    $parts = parse_url((string)$url);
    if (!is_array($parts) || !isset($parts['host'])) {
        return (string)$url;
    }

    return $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
}

function llmstats_metric($label, $value, $extra = [])
{
    return array_merge(['label' => $label, 'value' => (string)$value, 'small' => '', 'note' => '', 'tone' => '', 'pips' => false], $extra);
}

function llmstats_server_is_online($type, $results)
{
    $ok = function($key) use ($results) {
        return ($results[$key]['code'] ?? 0) === 200;
    };

    if ($type === 'ollama') {
        return $ok('api_version') || $ok('ollama_tags');
    }
    if ($type === 'llama-server') {
        return $ok('llama_health') || $ok('llama_props') || $ok('llama_v1_models');
    }
    if ($type === 'llama-swap') {
        return $ok('swap_running') || $ok('llama_v1_models');
    }

    return false;
}

function llmstats_assemble_server_state($server, $results, $retry_seconds)
{
    $state = [
        'id' => $server['id'],
        'name' => $server['name'],
        'url' => $server['url'],
        'hostLabel' => llmstats_host_label($server['url']),
        'fields' => $server['fields'],
        'status' => 'offline',
        'statusLabel' => 'Offline',
        'dot' => 'offline',
        'type' => '',
        'typeLabel' => 'Unknown',
        'typeSource' => $server['type'] === 'auto' ? 'unknown' : 'manual',
        'version' => '',
        'error' => '',
        'retrySeconds' => $retry_seconds,
        'metrics' => [],
        'models' => [],
        'modelCount' => 0,
        'loadedCount' => 0,
        'supportsModelActions' => false,
        'supportsPause' => false,
        'paused' => false,
        'uiUrl' => '',
        'chipMeta' => 'offline'
    ];

    $detected = llmstats_detect_server_type($results);
    $type = $server['type'] !== 'auto' ? $server['type'] : $detected;
    if ($server['type'] === 'auto' && $detected !== '') {
        $state['typeSource'] = 'auto';
    }
    $state['type'] = $type;
    $state['typeLabel'] = llmstats_type_label($type);

    if (!llmstats_server_is_online($type, $results)) {
        $keys = array_diff(array_keys(llmstats_server_probe_requests($server)), ['swap_events']);
        $failure = llmstats_classify_failure($results, $keys);
        $state['status'] = $failure['status'];
        $state['statusLabel'] = $failure['label'];
        $state['error'] = $failure['error'];
        if ($server['type'] === 'auto' && $detected === '' && $failure['status'] === 'error') {
            $state['error'] = 'Detection failed';
        }
        $state['metrics'] = [
            llmstats_metric('Status', $state['statusLabel'], ['tone' => 'err', 'note' => $state['hostLabel']]),
            llmstats_metric('Error', $state['error']),
            llmstats_metric('Type', $state['typeLabel'])
        ];
        return $state;
    }

    $state['status'] = 'online';
    $state['statusLabel'] = 'Online';
    $state['dot'] = 'online';

    $version = llmstats_http_json($results['api_version'] ?? null);
    $slots = ['total' => 0, 'busy' => 0];
    $is_router = false;
    $inflight = 0;
    if ($type === 'ollama') {
        $state['supportsModelActions'] = true;
        $state['version'] = (string)($version['version'] ?? '');
        $state['models'] = llmstats_build_ollama_models($results);
    } elseif ($type === 'llama-swap') {
        $frames = llmstats_sse_frames($results['swap_events'] ?? null);
        $state['supportsModelActions'] = true;
        $state['supportsPause'] = isset($frames['pauseChanged']);
        $state['paused'] = !empty($frames['pauseChanged']['paused']);
        $state['version'] = isset($version['commit']) ? (string)($version['version'] ?? '') : '';
        $state['uiUrl'] = rtrim($server['url'], '/') . '/ui/';
        $inflight = is_array($frames['inflight']['requests'] ?? null) ? count($frames['inflight']['requests']) : 0;
        $state['models'] = llmstats_build_swap_models($results, $frames, $state['paused']);
    } else {
        $slots = llmstats_parse_llama_slots($results);
        $is_router = llmstats_llama_is_router(llmstats_http_json($results['llama_models'] ?? null));
        $state['supportsModelActions'] = $is_router;
        $state['models'] = llmstats_build_llama_models($results, $is_router, $slots['busy'], $slots['total']);
    }
    $state['models'] = llmstats_sort_models($state['models']);

    $loaded = 0;
    $busy = 0;
    $memory = 0.0;
    foreach ($state['models'] as $model) {
        if (!empty($model['loaded'])) {
            $loaded++;
            $memory += (float)($model['memoryBytes'] ?? 0);
        }
        if (($model['state'] ?? '') === 'busy') {
            $busy++;
        }
    }
    $state['modelCount'] = count($state['models']);
    $state['loadedCount'] = $loaded;
    if ($busy > 0) {
        $state['dot'] = 'busy';
    }
    $state['chipMeta'] = $loaded . '/' . $state['modelCount'] . ($state['paused'] ? ' · paused' : ($busy > 0 ? ' · busy' : ''));

    $version_label = $state['version'] === '' ? '' : (ctype_digit(substr($state['version'], 0, 1)) ? 'v' : '') . $state['version'];
    $metrics = [
        llmstats_metric('Status', $state['paused'] ? 'Paused' : 'Online', [
            'tone' => $state['paused'] ? 'warn' : 'ok',
            'small' => $version_label,
            'note' => $state['hostLabel']
        ]),
        llmstats_metric($type === 'llama-swap' ? 'Ready' : 'Loaded', $loaded, ['small' => '/ ' . $state['modelCount'], 'pips' => true])
    ];
    if ($type === 'ollama') {
        $parts = explode(' ', llmstats_format_bytes($memory));
        $metrics[] = llmstats_metric('Memory', $parts[0] !== '' ? $parts[0] : '0', ['small' => $parts[1] ?? 'GB', 'note' => 'in use by loaded models']);
    } elseif ($type === 'llama-swap') {
        $metrics[] = llmstats_metric('In flight', $inflight, [
            'small' => $inflight === 1 ? 'request' : 'requests',
            'note' => $state['paused'] ? 'inference paused' : ''
        ]);
    } elseif ($slots['total'] > 0) {
        $metrics[] = llmstats_metric('Slots', $slots['busy'], ['small' => 'busy / ' . $slots['total'], 'note' => $is_router ? 'router mode' : 'single model']);
    } else {
        $metrics[] = llmstats_metric('Mode', $is_router ? 'Router' : 'Single');
    }
    $state['metrics'] = $metrics;

    return $state;
}

function llmstats_collect_server_states($servers, $retry_seconds)
{
    $requests = [];
    foreach ($servers as $server) {
        foreach (llmstats_server_probe_requests($server) as $key => $request) {
            $requests[$server['id'] . '|' . $key] = $request;
        }
    }

    $results = llmstats_http_multi($requests);

    $states = [];
    foreach ($servers as $server) {
        $server_results = [];
        $prefix = $server['id'] . '|';
        foreach ($results as $key => $result) {
            if (strpos($key, $prefix) === 0) {
                $server_results[substr($key, strlen($prefix))] = $result;
            }
        }
        $states[] = llmstats_assemble_server_state($server, $server_results, $retry_seconds);
    }

    return $states;
}

function llmstats_resolve_server_type($server)
{
    if ($server['type'] !== 'auto') {
        return $server['type'];
    }

    $results = llmstats_http_multi([
        'api_version' => llmstats_server_request($server, '/api/version'),
        'swap_running' => llmstats_server_request($server, '/running'),
        'llama_health' => llmstats_server_request($server, '/health'),
        'llama_props' => llmstats_server_request($server, '/props?autoload=false')
    ]);

    return llmstats_detect_server_type($results);
}

function llmstats_unload_requests($server, $type, $models)
{
    $requests = [];

    foreach ($models as $index => $model) {
        if ($type === 'ollama') {
            $requests['unload' . $index] = llmstats_server_request($server, '/api/generate', [
                'method' => 'POST',
                'body' => json_encode(['model' => $model, 'keep_alive' => 0])
            ]);
        } elseif ($type === 'llama-swap') {
            $requests['unload' . $index] = llmstats_server_request($server, '/api/models/unload/' . llmstats_url_path_segments($model), ['method' => 'POST']);
        } else {
            $requests['unload' . $index] = llmstats_server_request($server, '/models/unload', [
                'method' => 'POST',
                'body' => json_encode(['model' => $model])
            ]);
        }
    }

    return $requests;
}

function llmstats_load_request($server, $type, $model)
{
    if ($type === 'ollama') {
        return llmstats_server_request($server, '/api/generate', [
            'method' => 'POST',
            'body' => json_encode(['model' => $model, 'prompt' => '', 'stream' => false])
        ]);
    }
    if ($type === 'llama-swap') {
        // No load endpoint: any upstream request starts the model. The swap keeps
        // running after we stop waiting, so a short timeout is enough.
        return llmstats_server_request($server, '/upstream/' . llmstats_url_path_segments($model) . '/health', ['timeout' => 10]);
    }

    return llmstats_server_request($server, '/models/load', [
        'method' => 'POST',
        'body' => json_encode(['model' => $model])
    ]);
}

function llmstats_action_error($result, $type, $verb)
{
    $code = (int)($result['code'] ?? 0);

    if ($type === 'llama-swap' && $verb === 'load') {
        // Upstream errors (e.g. 503 while loading) mean the start was triggered;
        // only llama-swap's own error envelope is a real failure.
        $from_swap = strpos((string)($result['body'] ?? ''), '"src":"llama-swap"') !== false;
        if (($result['errno'] ?? 0) === 28 || ($code > 0 && ($code < 400 || !$from_swap))) {
            return '';
        }
    }

    if ($code >= 200 && $code < 300) {
        $body = llmstats_json_body($result);
        if (is_array($body) && isset($body['success']) && $body['success'] === false) {
            $message = (string)($body['error']['message'] ?? ($body['message'] ?? ''));
            return $message !== '' ? $message : 'Server rejected ' . $verb;
        }

        return '';
    }

    if ($code > 0) {
        $error = 'HTTP ' . $code;
        $body = llmstats_json_body($result);
        if (is_array($body)) {
            $message = (string)($body['error']['message'] ?? ($body['message'] ?? ''));
            if ($message !== '') {
                $error .= ': ' . $message;
            }
        }
        if ($type === 'llama-server' && $code === 404) {
            $error .= ' (' . $verb . ' requires llama-server router mode)';
        }
        return $error;
    }

    $detail = trim((string)($result['error'] ?? ''));
    if (($result['errno'] ?? 0) === 28) {
        return $detail !== '' ? 'Timeout: ' . $detail : 'Timeout';
    }

    return $detail !== '' ? $detail : 'No connection';
}

function llmstats_run_load($server, $model)
{
    $type = llmstats_resolve_server_type($server);
    if (!llmstats_known_type($type)) {
        return ['ok' => false, 'error' => 'Server type could not be determined.'];
    }

    $results = llmstats_http_multi(['load' => llmstats_load_request($server, $type, $model)], 3, 60);
    $error = llmstats_action_error($results['load'] ?? [], $type, 'load');
    if ($error === '') {
        return ['ok' => true, 'loaded' => 1];
    }

    return ['ok' => false, 'error' => 'Load failed: ' . $error];
}

function llmstats_run_unload($server, $models)
{
    $type = llmstats_resolve_server_type($server);
    if (!llmstats_known_type($type)) {
        return ['ok' => false, 'error' => 'Server type could not be determined.'];
    }

    $results = llmstats_http_multi(llmstats_unload_requests($server, $type, $models), 3, 20);

    $unloaded = 0;
    $errors = [];
    foreach ($results as $result) {
        $error = llmstats_action_error($result, $type, 'unload');
        if ($error === '') {
            $unloaded++;
        } else {
            $errors[] = $error;
        }
    }

    if ($unloaded === count($models)) {
        return ['ok' => true, 'unloaded' => $unloaded];
    }

    return [
        'ok' => false,
        'unloaded' => $unloaded,
        'error' => 'Unload failed: ' . implode(', ', array_unique($errors))
    ];
}

function llmstats_run_swap_post($server, $path, $verb)
{
    if (llmstats_resolve_server_type($server) !== 'llama-swap') {
        return ['ok' => false, 'error' => ucfirst($verb) . ' is only supported by llama-swap.'];
    }

    $results = llmstats_http_multi(['action' => llmstats_server_request($server, $path, ['method' => 'POST'])], 3, 30);
    $error = llmstats_action_error($results['action'] ?? [], 'llama-swap', $verb);

    return $error === '' ? ['ok' => true] : ['ok' => false, 'error' => ucfirst($verb) . ' failed: ' . $error];
}

function llmstats_loaded_model_names($server)
{
    $results = llmstats_http_multi(llmstats_server_probe_requests($server));
    $state = llmstats_assemble_server_state($server, $results, 0);

    $names = [];
    foreach ($state['models'] as $model) {
        if (!empty($model['loaded']) && !empty($model['canUnload'])) {
            $names[] = $model['name'];
        }
    }

    return $names;
}

function llmstats_post_model_name()
{
    $model = preg_replace('/[\x00-\x1F\x7F]/', '', trim((string)($_POST['model'] ?? '')));
    if (!is_string($model) || $model === '' || strlen($model) > 512) {
        return '';
    }

    return $model;
}

function llmstats_validate_csrf()
{
    // Unraid's local_prepend.php already validates csrf_token on every POST
    // and then unsets it from $_POST, so the token is normally gone by the
    // time this script runs; $_REQUEST still holds a copy.
    $token = (string)($_POST['csrf_token'] ?? ($_POST['csrfToken'] ?? ($_REQUEST['csrf_token'] ?? '')));
    $expected = llmstats_csrf_token();

    if ($token !== '' && $expected !== '') {
        return hash_equals($expected, $token);
    }

    // No token visible (consumed upstream or never issued): require a strict
    // same-origin AJAX request instead.
    return llmstats_is_same_origin_ajax();
}

function llmstats_json_response($data, $http_status = 200)
{
    http_response_code($http_status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-cache, must-revalidate');
    header('Expires: Mon, 26 Jul 1997 05:00:00 GMT');

    $json = json_encode($data, llmstats_json_options());
    echo $json !== false ? $json : '{}';
    exit;
}

function llmstats_find_server($servers, $id)
{
    foreach ($servers as $server) {
        if ($server['id'] === $id) {
            return $server;
        }
    }

    return null;
}

$cfg = llmstats_read_cfg('llmstats');
$servers = llmstats_parse_servers($cfg['SERVERS'] ?? '');
$refresh_interval = llmstats_clamp_refresh_interval($cfg['REFRESH_INTERVAL'] ?? 10);

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$action = $_GET['action'] ?? ($_POST['action'] ?? '');

if ($method === 'GET' && $action === 'get_server_states') {
    llmstats_json_response([
        'servers' => llmstats_collect_server_states($servers, $refresh_interval),
        'confirmUnload' => ($cfg['CONFIRM_UNLOAD'] ?? '1') === '1',
        'generatedAt' => date('H:i:s')
    ]);
}

if ($method === 'POST' && $action === 'test_server') {
    // Probing arbitrary URLs is an SSRF primitive; only allow same-origin AJAX.
    if (!llmstats_is_same_origin_ajax() || !llmstats_validate_csrf()) {
        llmstats_json_response(['ok' => false, 'error' => 'Invalid request origin.'], 403);
    }

    $url = llmstats_sanitize_server_url($_POST['url'] ?? '');
    if ($url === '') {
        llmstats_json_response(['ok' => false, 'error' => 'Invalid server URL. Use http:// or https://.']);
    }

    $type = (string)($_POST['type'] ?? 'auto');
    if (!in_array($type, llmstats_server_types(), true)) {
        $type = 'auto';
    }

    $api_key = llmstats_sanitize_api_key($_POST['apiKey'] ?? '');
    $saved = llmstats_find_server($servers, preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($_POST['server'] ?? '')));
    // Reuse the stored key only for its own URL so it is never sent elsewhere.
    if ($api_key === '' && $saved !== null && $saved['url'] === $url) {
        $api_key = $saved['apiKey'];
    }

    $probe = [
        'id' => 'test',
        'name' => 'Test',
        'url' => $url,
        'type' => $type,
        'fields' => llmstats_default_model_fields(),
        'apiKey' => $api_key
    ];
    $results = llmstats_http_multi(llmstats_server_probe_requests($probe));
    $state = llmstats_assemble_server_state($probe, $results, $refresh_interval);

    llmstats_json_response([
        'ok' => $state['status'] === 'online',
        'status' => $state['status'],
        'statusLabel' => $state['statusLabel'],
        'type' => $state['type'],
        'typeLabel' => $state['typeLabel'],
        'typeSource' => $state['typeSource'],
        'error' => $state['error'],
        'modelCount' => $state['modelCount'],
        'loadedCount' => $state['loadedCount'],
        'supportsModelActions' => $state['supportsModelActions']
    ]);
}

$model_actions = ['load_model', 'unload_model', 'unload_all', 'pause_server', 'resume_server'];
if ($method === 'POST' && in_array($action, $model_actions, true)) {
    if (!llmstats_validate_csrf()) {
        llmstats_json_response(['ok' => false, 'error' => 'Invalid CSRF token.'], 403);
    }

    $server_id = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($_POST['server'] ?? ''));
    $server = llmstats_find_server($servers, $server_id);
    if ($server === null) {
        llmstats_json_response(['ok' => false, 'error' => 'Unknown server.'], 400);
    }

    if ($action === 'pause_server') {
        llmstats_json_response(llmstats_run_swap_post($server, '/api/models/pause', 'pause'));
    }
    if ($action === 'resume_server') {
        llmstats_json_response(llmstats_run_swap_post($server, '/api/models/resume', 'resume'));
    }

    if ($action === 'unload_all') {
        if (llmstats_resolve_server_type($server) === 'llama-swap') {
            llmstats_json_response(llmstats_run_swap_post($server, '/api/models/unload', 'unload'));
        }
        $models = llmstats_loaded_model_names($server);
        if (empty($models)) {
            llmstats_json_response(['ok' => true, 'unloaded' => 0]);
        }
        llmstats_json_response(llmstats_run_unload($server, $models));
    }

    $model = llmstats_post_model_name();
    if ($model === '') {
        llmstats_json_response(['ok' => false, 'error' => 'Invalid model name.'], 400);
    }

    if ($action === 'load_model') {
        llmstats_json_response(llmstats_run_load($server, $model));
    }

    llmstats_json_response(llmstats_run_unload($server, [$model]));
}

llmstats_json_response(['error' => 'Invalid action'], 400);
