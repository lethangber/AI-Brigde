(function () {
  'use strict';

  var data = window.AIB_CONNECT;
  var name = data.name;
  var url = data.url;
  var state = { tool: data.tool, method: data.method };
  var secret = data.secret;

  function json(value) {
    return JSON.stringify(value, null, 2);
  }

  // A header value can hold spaces, which breaks mcp-remote's arguments on Windows, so it travels in an env var.
  function bridge(header) {
    var server = { command: 'npx', args: ['-y', 'mcp-remote', url] };
    if (header) {
      server.args.push('--header', 'Authorization:${AIB_AUTH}');
      server.env = { AIB_AUTH: header };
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
      if (header) server.headers = { Authorization: header };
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
      if (h) cmd += ' --header "Authorization: ' + h + '"';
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
      return { where: 'Add to ~/.codex/config.toml (Windows: %USERPROFILE%/.codex/config.toml), then start a new Codex chat. Keep this secret out of Git.', text: '[mcp_servers.' + name + ']\nurl = ' + JSON.stringify(url) + '\nhttp_headers = { Authorization = ' + JSON.stringify(h) + ' }' };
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

  function $(id) { return document.getElementById(id); }
  function currentTool() {
    return TOOLS.find(function (t) { return t.id === state.tool; }) || TOOLS[0];
  }
  function show(el, visible) { el.hidden = !visible; }

  function buildPrompt(result, header) {
    return [
      'I want to add this WordPress site as an MCP server to this AI tool.',
      '',
      'Connection details:',
      '- Server name: ' + name,
      '- Server URL: ' + url,
      header ? '- Authentication: send the HTTP header "Authorization: ' + header + '"' : '- Authentication: OAuth. Sign-in happens in the browser and I will approve it.',
      '',
      'Use exactly this configuration. ' + result.where,
      '',
      result.text,
      '',
      'Do not ask me to confirm choices already specified above. After writing the config, reload the MCP session if the client needs it, then verify by listing the server\'s tools and calling site_info. If that fails, show me the exact error before proposing changes. If you cannot change the config of this tool from here, tell me to apply the configuration manually.',
    ].join('\n');
  }

  function render() {
    var tool = currentTool();
    if (tool.web) state.method = 'oauth';

    document.querySelectorAll('#aib-tools .aib-pill').forEach(function (pill) {
      pill.setAttribute('aria-pressed', String(pill.dataset.tool === tool.id));
    });
    document.querySelectorAll('.aib-method').forEach(function (button) {
      button.setAttribute('aria-pressed', String(button.dataset.method === state.method));
      button.hidden = !!tool.web && button.dataset.method !== 'oauth';
    });
    document.querySelectorAll('form input[name=tool]').forEach(function (input) { input.value = tool.id; });

    var labelInput = $('aib-label');
    if (labelInput && !labelInput.dataset.touched) labelInput.value = tool.label;

    var hasSecret = secret && secret.method === state.method;
    show($('aib-form-token'), state.method === 'token' && !hasSecret);
    show($('aib-form-app-password'), state.method === 'app-password' && !hasSecret);
    show($('aib-once'), !!hasSecret);

    var ready = state.method === 'oauth' || hasSecret;
    show($('aib-prompt-box'), ready && !tool.web);
    show($('aib-manual-box'), ready);
    $('aib-intro').textContent = '';
    if (!ready) return;

    var header = hasSecret ? secret.header : '';
    if (tool.web) {
      $('aib-intro').textContent = tool.web.steps + (data.publicHttps ? '' : ' This tool connects from the internet, so it cannot reach this site until the site is on public HTTPS.');
      $('aib-where').textContent = 'Server URL:';
      $('aib-snippet').textContent = url;
      return;
    }

    var result = tool.config(header);
    $('aib-where').textContent = result.where;
    $('aib-snippet').textContent = result.text;
    $('aib-prompt').textContent = buildPrompt(result, header);
    show($('aib-prompt-warning'), !!header);
    if (secret && secret.note) $('aib-intro').textContent = secret.note;
  }

  var toolsBox = $('aib-tools');
  TOOLS.forEach(function (tool) {
    var pill = document.createElement('button');
    pill.type = 'button';
    pill.className = 'aib-pill';
    pill.dataset.tool = tool.id;
    pill.textContent = tool.label;
    pill.addEventListener('click', function () { state.tool = tool.id; render(); });
    toolsBox.appendChild(pill);
  });

  document.querySelectorAll('.aib-method').forEach(function (button) {
    button.addEventListener('click', function () { state.method = button.dataset.method; render(); });
  });

  document.querySelectorAll('[data-copy]').forEach(function (button) {
    button.addEventListener('click', function () {
      var original = button.textContent;
      navigator.clipboard.writeText($(button.dataset.copy).textContent).then(function () {
        button.textContent = 'Copied';
        setTimeout(function () { button.textContent = original; }, 1500);
      });
    });
  });

  var labelField = $('aib-label');
  if (labelField) labelField.addEventListener('input', function () { labelField.dataset.touched = '1'; });

  render();
})();
