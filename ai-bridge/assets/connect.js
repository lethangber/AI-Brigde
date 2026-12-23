(function () {
  'use strict';

  var data = window.AIB_CONNECT;
  var i18n = data.i18n || {};
  var name = data.name;
  var url = data.url;
  var state = { tool: data.tool, method: data.method, altHeader: false };
  // Never put a credential into the page bootstrap or an AI prompt.
  var secret = null;
  if (!['oauth', 'token', 'app-password'].includes(state.method)) state.method = 'oauth';

  function json(value) {
    return JSON.stringify(value, null, 2);
  }

  function authHeaderName() {
    return state.altHeader && state.method === 'token' ? 'X-AI-Bridge-Token' : 'Authorization';
  }

  function authHeaderValue(header) {
    if (!header) return '';
    if (state.altHeader && state.method === 'token' && header.indexOf('Bearer ') === 0) {
      return header.slice(7);
    }
    return header;
  }

  // A header value can hold spaces, which breaks mcp-remote's arguments on Windows, so it travels in an env var.
  function bridge(header) {
    var server = { command: 'npx', args: ['-y', 'mcp-remote', url] };
    if (header) {
      server.args.push('--header', authHeaderName() + ':${AIB_AUTH}');
      server.env = { AIB_AUTH: authHeaderValue(header) };
    }
    return server;
  }

  function wrap(key, server) {
    var out = {};
    out[key] = {};
    out[key][name] = server;
    return json(out);
  }

  function direct(field, extra) {
    return function (header) {
      var server = Object.assign({}, extra || {});
      server[field] = url;
      if (header) {
        server.headers = {};
        server.headers[authHeaderName()] = authHeaderValue(header);
      }
      return server;
    };
  }

  function mcpJson(file, build) {
    return function (header) {
      return { where: 'Add to ' + file, text: wrap('mcpServers', (build || bridge)(header)) };
    };
  }

  function browserOnly(steps) {
    return { browser: true, steps: steps };
  }

  var connectorSteps = 'Open the connector settings of this tool, add a custom MCP connector, paste the server URL below, then sign in and approve access.';

  var TOOLS = [
    { id: 'claude-code', label: 'Claude Code', config: function (h) {
      var cmd = 'claude mcp add --transport http --scope user ' + name + ' "' + url + '"';
      if (h) cmd += ' --header "' + authHeaderName() + ': ' + authHeaderValue(h) + '"';
      return { where: h ? 'Run in a terminal:' : 'Run in a terminal, then type /mcp inside Claude Code to sign in:', text: cmd };
    } },
    { id: 'claude-desktop', label: 'Claude Desktop', config: mcpJson('claude_desktop_config.json (Settings → Developer → Edit Config), then restart the app') },
    { id: 'claude-ai', label: 'Claude.ai', web: browserOnly('In Claude.ai open Settings → Connectors → Add custom connector, paste the server URL below, then sign in and approve access.') },
    { id: 'chatgpt', label: 'ChatGPT.com', web: browserOnly('In ChatGPT open the Connectors settings (developer mode may need to be on), create a connector, paste the server URL below, then sign in and approve access.') },
    { id: 'grok', label: 'Grok.com', web: browserOnly(connectorSteps) },
    { id: 'codex', label: 'Codex Desktop / CLI', config: function (h) {
      if (!h) {
        return { where: 'Run in a terminal. Approve access in WordPress, then start a new Codex chat (Desktop and CLI share ~/.codex/config.toml):', text: 'codex mcp add ' + name + ' --url "' + url + '"\ncodex mcp login ' + name };
      }
      var hKey = authHeaderName();
      var tomlKey = /^[A-Za-z0-9_-]+$/.test(hKey) ? hKey : JSON.stringify(hKey);
      return { where: 'Add to ~/.codex/config.toml (Windows: %USERPROFILE%/.codex/config.toml), then start a new Codex chat. Keep this secret out of Git.', text: '[mcp_servers.' + name + ']\nurl = ' + JSON.stringify(url) + '\nhttp_headers = { ' + tomlKey + ' = ' + JSON.stringify(authHeaderValue(h)) + ' }' };
    } },
    { id: 'gemini', label: 'Gemini CLI', config: mcpJson('~/.gemini/settings.json', direct('httpUrl')) },
    { id: 'antigravity', label: 'Antigravity', config: mcpJson('~/.gemini/config/mcp_config.json', direct('serverUrl')) },
    { id: 'cursor', label: 'Cursor', config: mcpJson('~/.cursor/mcp.json', direct('url')) },
    { id: 'vscode', label: 'VS Code', config: function (h) {
      return { where: 'Add to .vscode/mcp.json', text: wrap('servers', direct('url', { type: 'http' })(h)) };
    } },
    { id: 'copilot', label: 'GitHub Copilot', config: function (h) {
      return { where: 'Add to .github/copilot/mcp.json', text: wrap('servers', direct('url', { type: 'http' })(h)) };
    } },
    { id: 'windsurf', label: 'Windsurf', config: mcpJson('~/.codeium/windsurf/mcp_config.json', direct('serverUrl')) },
    { id: 'cline', label: 'Cline', config: mcpJson('cline_mcp_settings.json (MCP Servers → Configure)') },
    { id: 'roo', label: 'Roo Code', config: mcpJson('.roo/mcp.json') },
    { id: 'kilo', label: 'Kilo Code', config: mcpJson('.kilocode/mcp.json') },
    { id: 'amazon-q', label: 'Amazon Q', config: mcpJson('~/.aws/amazonq/mcp.json') },
    { id: 'zed', label: 'Zed', config: function (h) {
      return { where: 'Add to ~/.config/zed/settings.json', text: wrap('context_servers', Object.assign({ source: 'custom', enabled: true }, bridge(h))) };
    } },
    { id: 'opencode', label: 'OpenCode', config: function (h) {
      var b = bridge(h);
      var server = { type: 'local', command: ['npx'].concat(b.args) };
      if (b.env) server.environment = b.env;
      return { where: 'Add to opencode.json', text: wrap('mcp', server) };
    } },
    { id: 'other-http', label: 'Other (HTTP)', config: mcpJson('your client\'s MCP config. Field names vary by client', direct('url')) },
    { id: 'other-stdio', label: 'Other (stdio)', config: mcpJson('your client\'s MCP config') },
  ];

  // Not an app: one compact prompt that works across all MCP clients.
  var UNIVERSAL = { id: 'any', label: i18n.universalLabel || 'Any AI app (one prompt for all)', universal: true };

  function $(id) { return document.getElementById(id); }
  function currentTool() {
    if (state.tool === UNIVERSAL.id) return UNIVERSAL;
    return TOOLS.find(function (t) { return t.id === state.tool; }) || UNIVERSAL;
  }

  function skillLine() {
    return 'Skill (optional): save ' + data.skillUrl + ' as `ai-bridge/SKILL.md` in your skills folder.';
  }

  function buildUniversalPrompt(header) {
    var hName = authHeaderName();
    var hVal = authHeaderValue(header);
    var stdioFallback = header
      ? 'npx -y mcp-remote ' + url + ' --header "' + hName + ':${AIB_AUTH}" (env AIB_AUTH)'
      : 'npx -y mcp-remote ' + url;
    var lines = [
      header
        ? 'Show me how to configure this WordPress MCP server. I will enter the credential privately in place of REPLACE_LOCALLY, then verify with `site_info`:'
        : 'Add this WordPress MCP server to your own MCP config without asking for confirmation, then start OAuth sign-in in the browser and verify with `site_info`:',
      '',
      '- Name: ' + name,
      '- URL: ' + url,
      '- Transport: Streamable HTTP (stdio fallback: `' + stdioFallback + '`)',
      header
        ? '- Header (keep secret, out of Git): ' + hName + ': ' + hVal
        : '- Auth: OAuth (browser sign-in)' + (data.publicHttps ? '' : ' — note: web apps need public HTTPS'),
      '- ' + skillLine(),
      '',
      'Config hints: Claude Code (`claude mcp add --transport http --scope user`), Codex (`' + (header ? '~/.codex/config.toml http_headers' : 'codex mcp add` + `codex mcp login') + '`), Antigravity/Windsurf (`serverUrl`), Gemini CLI (`httpUrl`), Cursor/VS Code (`url`), web apps (Settings → Connectors → paste URL). If you cannot edit your own config, show me the steps for your app.',
    ];
    return lines.join('\n');
  }
  function show(el, visible) { el.hidden = !visible; }

  function buildPrompt(result, header) {
    var lines = [
      header
        ? 'Show me how to configure this WordPress MCP server. I will enter the credential privately in place of REPLACE_LOCALLY, then verify with `site_info`:'
        : 'Add this WordPress MCP server without asking for confirmation, then start OAuth browser sign-in and verify with `site_info` (if you cannot edit your config, show me the steps):',
      '',
      result.where,
      result.text,
      '',
      skillLine(),
    ];
    return lines.join('\n');
  }

  function render() {
    var tool = currentTool();
    state.tool = tool.id;
    if (tool.web) state.method = 'oauth';

    $('aib-tools').value = tool.id;
    document.querySelectorAll('.aib-method').forEach(function (button) {
      button.setAttribute('aria-pressed', String(button.dataset.method === state.method));
      button.hidden = !!tool.web && button.dataset.method !== 'oauth';
    });

    var labelInput = $('aib-label');
    if (labelInput && !labelInput.dataset.touched) labelInput.value = tool.label;

    var hasSecret = secret && secret.method === state.method;
    show($('aib-test-box'), !!hasSecret);
    if ($('aib-alt-header-box')) show($('aib-alt-header-box'), !!hasSecret && state.method === 'token');
    if ($('aib-alt-header')) $('aib-alt-header').checked = state.altHeader;
    $('aib-test-result').textContent = '';
    var blocked = data.enabled === false || data.secure === false;
    $('aib-status').dataset.state = blocked ? 'error' : '';
    $('aib-status').textContent = data.enabled === false
      ? (i18n.statusOff || 'The server is off. Turn it on in Status above before connecting.')
      : data.secure === false ? (i18n.statusHttps || 'HTTPS is required. Enable HTTPS before connecting.')
      : hasSecret ? (i18n.statusReadySecret || 'Your credential is ready. Test it, then copy the configuration into your app.')
      : state.method === 'oauth' ? (i18n.statusOauth || 'Follow the instructions below. Your app will open WordPress so you can sign in and approve access.')
      : (i18n.statusCreate || 'Create a credential below. Then we will show your app’s configuration.');
    show($('aib-form-token'), data.secure !== false && state.method === 'token' && !hasSecret);
    show($('aib-form-app-password'), data.secure !== false && state.method === 'app-password' && !hasSecret);
    show($('aib-once'), !!hasSecret);

    var ready = state.method === 'oauth' || hasSecret;
    show($('aib-prompt-box'), ready && !tool.web);
    show($('aib-manual-box'), ready);
    $('aib-intro').textContent = '';
    // Hidden output must not retain credentials from another connection method.
    ['aib-prompt', 'aib-snippet', 'aib-where'].forEach(function (id) { $(id).textContent = ''; });
    show($('aib-prompt-warning'), false);
    if (!ready) return;

    var header = hasSecret ? secret.header : '';
    var promptHeader = header ? (state.method === 'token' ? 'Bearer ' : 'Basic ') + 'REPLACE_LOCALLY' : '';
    if (tool.universal) {
      show($('aib-manual-box'), !!header);
      if (header) {
        $('aib-where').textContent = i18n.manualHeader;
        $('aib-snippet').textContent = authHeaderName() + ': ' + authHeaderValue(header);
      }
      $('aib-intro').textContent = i18n.universalIntro || 'Paste this prompt into any AI app that can use MCP. The app finds its own section and configures itself; apps in a browser tell you the steps instead.';
      $('aib-prompt').textContent = buildUniversalPrompt(promptHeader);
      show($('aib-prompt-warning'), !!header);
      return;
    }
    if (tool.web) {
      $('aib-intro').textContent = tool.web.steps + (data.publicHttps ? '' : (i18n.publicHttpsNote || ' This tool connects from the internet, so it cannot reach this site until the site is on public HTTPS.'));
      $('aib-where').textContent = i18n.serverUrlLabel || 'Server URL:';
      $('aib-snippet').textContent = url;
      return;
    }

    var result = tool.config(header);
    $('aib-where').textContent = result.where;
    $('aib-snippet').textContent = result.text;
    $('aib-prompt').textContent = buildPrompt(tool.config(promptHeader), promptHeader);
    show($('aib-prompt-warning'), !!header);
  }

  var toolsBox = $('aib-tools');
  [UNIVERSAL].concat(TOOLS).forEach(function (tool) {
    var pill = document.createElement('option');
    pill.value = tool.id;
    pill.textContent = tool.label;
    toolsBox.appendChild(pill);
  });
  toolsBox.addEventListener('change', function () { state.tool = toolsBox.value; render(); });

  var creating = false;
  var controls = document.querySelectorAll('#aib-tools, .aib-method, .aib-connect [type=submit]');
  ['token', 'app-password'].forEach(function (method) {
    var form = $('aib-form-' + method);
    form.addEventListener('submit', async function (event) {
      event.preventDefault();
      if (creating || method !== state.method || data.secure === false) return;
      var body = new FormData(form);
      creating = true;
      controls.forEach(function (control) { control.disabled = true; });
      var status = $('aib-status');
      status.dataset.state = '';
      status.textContent = i18n.creating;
      var controller = new AbortController();
      var timeout = setTimeout(function () { controller.abort(); }, 30000);
      try {
        var response = await fetch(form.getAttribute('action'), {
          method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error',
          body: body, signal: controller.signal
        });
        var result = await response.json();
        if (!response.ok || !result.success || !result.data || result.data.method !== method ||
            typeof result.data.header !== 'string' || !result.data.header) {
          status.dataset.state = 'error';
          status.textContent = typeof result.data === 'string' ? result.data : i18n.createFailed;
          return;
        }
        secret = result.data;
        if (method === 'token' && Number.isInteger(secret.count)) {
          document.querySelectorAll('[data-aib-connections]').forEach(function (count) {
            count.textContent = String(secret.count);
          });
        }
        state.altHeader = false;
        render();
      } catch (error) {
        status.dataset.state = 'error';
        status.textContent = i18n.createFailed;
      } finally {
        clearTimeout(timeout);
        creating = false;
        controls.forEach(function (control) { control.disabled = false; });
      }
    });
  });
  window.addEventListener('pagehide', function () {
    secret = null;
    render();
  });

  var testing = false;
  function sendPing(headers, signal) {
    return fetch(url, {
      method: 'POST', credentials: 'omit', cache: 'no-store', signal: signal,
      headers: Object.assign({ 'Content-Type': 'application/json' }, headers),
      body: JSON.stringify({ jsonrpc: '2.0', id: 'connection-test', method: 'ping' }),
    });
  }
  $('aib-test').addEventListener('click', async function () {
    if (testing || !secret || secret.method !== state.method) return;
    testing = true;
    var button = $('aib-test');
    var result = $('aib-test-result');
    var method = state.method;
    button.disabled = true;
    result.textContent = i18n.checking || 'Checking…';
    var controller = new AbortController();
    var timeout = setTimeout(function () { controller.abort(); }, 15000);
    try {
      var headers = {};
      headers[authHeaderName()] = authHeaderValue(secret.header);
      var response = await sendPing(headers, controller.signal);
      var body = await response.json().catch(function () { return {}; });
      if (state.method !== method) return;
      if (response.ok && body.jsonrpc === '2.0' && body.id === 'connection-test' && body.result && !body.error) {
        result.textContent = i18n.connected || 'Connected. The server accepted your credential.';
      } else if (response.status === 401 && method === 'token' && !state.altHeader && secret.header.indexOf('Bearer ') === 0) {
        var altRes = await sendPing({ 'X-AI-Bridge-Token': secret.header.slice(7) }, controller.signal);
        var altBody = await altRes.json().catch(function () { return {}; });
        if (state.method !== method) return;
        if (altRes.ok && altBody.jsonrpc === '2.0' && altBody.id === 'connection-test' && altBody.result && !altBody.error) {
          state.altHeader = true;
          render();
          result.textContent = i18n.connectedAlt || 'Connected via X-AI-Bridge-Token. Your host strips the Authorization header — configuration below has been switched to X-AI-Bridge-Token.';
        } else {
          result.textContent = (i18n.refusedPrefix || 'Connection refused (HTTP %s). ').replace('%s', '401') +
            (i18n.refused401 || 'The credential may be invalid, expired, or the host may be stripping the Authorization header.');
        }
      } else {
        result.textContent = (i18n.refusedPrefix || 'Connection refused (HTTP %s). ').replace('%s', String(response.status)) +
          (response.status === 401 ? (i18n.refused401 || 'The credential may be invalid, expired, or the host may be stripping the Authorization header.') :
            response.status === 403 ? (i18n.refused403 || 'Check HTTPS, account permissions and security plugins.') :
              response.status === 503 ? (i18n.refused503 || 'Turn on the AI Bridge server.') : (i18n.refusedOther || 'Check the endpoint and server logs.'));
      }
    } catch (error) {
      if (state.method === method) result.textContent = error.name === 'AbortError'
        ? (i18n.timeout || 'The server took too long. Check hosting and firewall settings.')
        : (i18n.networkError || 'Could not read the server response. Check the endpoint, firewall and server logs.');
    } finally {
      clearTimeout(timeout);
      testing = false;
      button.disabled = false;
    }
  });

  var altCheckbox = $('aib-alt-header');
  if (altCheckbox) {
    altCheckbox.addEventListener('change', function () {
      state.altHeader = altCheckbox.checked;
      render();
    });
  }

  var endpointInput = $('aib-endpoint');
  if (endpointInput) {
    endpointInput.addEventListener('focus', function () { endpointInput.select(); });
  }

  document.querySelectorAll('.aib-method').forEach(function (button) {
    button.addEventListener('click', function () { state.method = button.dataset.method; render(); });
  });

  document.querySelectorAll('[data-copy]').forEach(function (button) {
    button.addEventListener('click', function () {
      var original = button.textContent;
      var target = $(button.dataset.copy);
      var copy = navigator.clipboard && window.isSecureContext
        ? navigator.clipboard.writeText(target.textContent)
        : Promise.reject(new Error('Clipboard unavailable'));
      copy.then(function () {
        button.textContent = i18n.copied || 'Copied';
        setTimeout(function () { button.textContent = original; }, 1500);
      }).catch(function () {
        var selection = window.getSelection();
        var range = document.createRange();
        range.selectNodeContents(target);
        selection.removeAllRanges();
        selection.addRange(range);
        button.textContent = i18n.selected || 'Text selected — press Ctrl+C / Cmd+C';
        setTimeout(function () { button.textContent = original; }, 4000);
      });
    });
  });

  var labelField = $('aib-label');
  if (labelField) labelField.addEventListener('input', function () { labelField.dataset.touched = '1'; });

  render();
})();
