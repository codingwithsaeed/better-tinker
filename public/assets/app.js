(() => {
  'use strict';

  const PHP_KEYWORDS = new Set([
    'abstract', 'and', 'array', 'as', 'break', 'callable', 'case', 'catch', 'class',
    'clone', 'const', 'continue', 'declare', 'default', 'die', 'do', 'echo', 'else',
    'elseif', 'empty', 'enddeclare', 'endfor', 'endforeach', 'endif', 'endswitch',
    'endwhile', 'enum', 'eval', 'exit', 'extends', 'false', 'final', 'finally', 'fn',
    'for', 'foreach', 'function', 'global', 'goto', 'if', 'implements', 'include',
    'include_once', 'instanceof', 'insteadof', 'interface', 'isset', 'list', 'match',
    'namespace', 'new', 'null', 'or', 'print', 'private', 'protected', 'public',
    'readonly', 'require', 'require_once', 'return', 'self', 'static', 'switch',
    'throw', 'trait', 'true', 'try', 'unset', 'use', 'var', 'while', 'xor', 'yield'
  ]);

  const state = {
    tabs: [],
    activeTabId: 'tab-1',
    savedSnippets: [],
    recentProjects: [],
    history: [],
    preferences: {
      driver: 'local',
      projectPath: '',
      phpBinary: '',
      dockerContainer: '',
      dockerWorkdir: '/var/www/html',
      rollbackTransaction: false,
      autoRun: false,
      splitDirection: 'horizontal',
      theme: 'dark',
      fontSize: 15
    },
    phpBinaries: [],
    dockerAvailable: false,
    containers: [],
    phpSymbols: {
      functions: [],
      classes: [],
      constants: []
    },
    introspection: {
      is_laravel: false,
      laravel_version: null,
      php_version: null,
      models: [],
      enums: [],
      classes: [],
      facades: {},
      tables: [],
      config_keys: [],
      routes: []
    },
    activeCursorLine: 1,
    lastResult: null,
    magicByLine: {},
    errorLine: null,
    isRunning: false,
    librarySubTab: 'snippets',
    envModalMode: 'playground',
    browserCurrentPath: '',
    browserParentPath: null,
    acItems: [],
    acIndex: 0,
    acReplaceRange: null,
    paletteItems: [],
    paletteIndex: 0
  };

  let saveTimer = null;
  let autoRunTimer = null;
  let pendingAutoRun = false;

  const $ = (id) => document.getElementById(id);

  const els = {
    workspaceSplit: $('workspaceSplit'),
    editorPane: $('editorPane'),
    editorStage: $('editorStage'),
    activeLineBar: $('activeLineBar'),
    errorLineBar: $('errorLineBar'),
    activeFileLabel: $('activeFileLabel'),
    btnInsertMagic: $('btnInsertMagic'),
    lineGutter: $('lineGutter'),
    codeCanvas: document.querySelector('.code-canvas'),
    monacoContainer: $('monacoContainer'),
    highlightLayer: $('highlightLayer'),
    highlightCode: $('highlightCode'),
    codeInput: $('codeInput'),
    acPopup: $('autocompletePopup'),
    cursorPosLabel: $('cursorPosLabel'),
    fontSizeLabel: $('fontSizeLabel'),
    scratchTabs: $('scratchTabs'),
    btnAddTab: $('btnAddTab'),
    btnOpenEnvModal: $('btnOpenEnvModal'),
    envDot: $('envDot'),
    envLabel: $('envLabel'),
    btnOpenPalette: $('btnOpenPalette'),
    paletteModal: $('paletteModal'),
    paletteInput: $('paletteInput'),
    paletteList: $('paletteList'),
    btnRollbackToggle: $('btnRollbackToggle'),
    btnAutoRunToggle: $('btnAutoRunToggle'),
    btnSplitToggle: $('btnSplitToggle'),
    iconSplitHorizontal: $('iconSplitHorizontal'),
    iconSplitVertical: $('iconSplitVertical'),
    btnLibraryToggle: $('btnLibraryToggle'),
    btnToggleTheme: $('btnToggleTheme'),
    iconThemeSun: $('iconThemeSun'),
    iconThemeMoon: $('iconThemeMoon'),
    btnRun: $('btnRun'),
    runIconPlay: $('runIconPlay'),
    runSpinner: $('runSpinner'),
    btnSaveSnippet: $('btnSaveSnippet'),
    btnFontDown: $('btnFontDown'),
    btnFontUp: $('btnFontUp'),
    splitDivider: $('splitDivider'),
    badgeQueries: $('badgeQueries'),
    badgeModels: $('badgeModels'),
    telemetryBar: $('telemetryBar'),
    telemetryRollback: $('telemetryRollback'),
    telemetryStats: $('telemetryStats'),
    btnClearOutput: $('btnClearOutput'),
    btnCopyResult: $('btnCopyResult'),
    resultContent: $('resultContent'),
    queriesContent: $('queriesContent'),
    modelsContent: $('modelsContent'),
    modelSearchInput: $('modelSearchInput'),
    libraryDrawer: $('libraryDrawer'),
    btnCloseDrawer: $('btnCloseDrawer'),
    btnLibSnippets: $('btnLibSnippets'),
    btnLibHistory: $('btnLibHistory'),
    librarySearchInput: $('librarySearchInput'),
    libraryContent: $('libraryContent'),
    envModal: $('envModal'),
    btnCloseEnvModal: $('btnCloseEnvModal'),
    segModePlayground: $('segModePlayground'),
    segModeLocal: $('segModeLocal'),
    segModeDocker: $('segModeDocker'),
    sectionPhpBin: $('sectionPhpBin'),
    sectionLocalFolder: $('sectionLocalFolder'),
    sectionDocker: $('sectionDocker'),
    phpBinarySelect: $('phpBinarySelect'),
    manualPathInput: $('manualPathInput'),
    btnGoPath: $('btnGoPath'),
    folderShortcuts: $('folderShortcuts'),
    recentProjectsRow: $('recentProjectsRow'),
    btnParentDir: $('btnParentDir'),
    browserCurrentPath: $('browserCurrentPath'),
    browserLaravelBadge: $('browserLaravelBadge'),
    btnSelectCurrentDir: $('btnSelectCurrentDir'),
    browserDirList: $('browserDirList'),
    dockerContainerSelect: $('dockerContainerSelect'),
    dockerWorkdirInput: $('dockerWorkdirInput'),
    btnRefreshContainers: $('btnRefreshContainers'),
    btnApplyDocker: $('btnApplyDocker'),
    snippetModal: $('snippetModal'),
    btnCloseSnippetModal: $('btnCloseSnippetModal'),
    snippetTitleInput: $('snippetTitleInput'),
    btnConfirmSaveSnippet: $('btnConfirmSaveSnippet'),
    toast: $('toast')
  };

  async function api(path, method = 'GET', body = null) {
    const opts = {
      method,
      headers: {
        Accept: 'application/json',
        'X-Better-Tinker': '1'
      }
    };
    if (body !== null) {
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(body);
    }
    const res = await fetch(path, opts);
    return await res.json();
  }

  function showToast(msg) {
    els.toast.textContent = msg;
    els.toast.style.display = 'block';
    clearTimeout(showToast._t);
    showToast._t = setTimeout(() => {
      els.toast.style.display = 'none';
    }, 2200);
  }

  function escapeHtml(str) {
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function shortClass(fqcn) {
    if (!fqcn) return 'Object';
    const parts = String(fqcn).split('\\');
    return parts[parts.length - 1];
  }

  function lineHeightPx() {
    return Math.round(Number(state.preferences.fontSize || 15) * 1.73);
  }

  function charWidthPx() {
    return Number(state.preferences.fontSize || 15) * 0.602;
  }

  function isEffectivelyEmptyPhp(raw) {
    const stripped = String(raw || '')
      .replace(/^\s*<\?(?:php|=)?/i, '')
      .replace(/\?>\s*$/, '')
      .replace(/\/\*[\s\S]*?\*\//g, '')
      .replace(/(?:\/\/|#)[^\n]*/g, '')
      .replace(/[\s;]+/g, '');
    return stripped === '';
  }

  // ---------------------------------------------------------------------------
  // PHP Syntax Highlighting + Pixel-Locked Gutter/Active-Line + Magic Badges
  // ---------------------------------------------------------------------------
  function highlightPhpLine(line) {
    let out = '';
    let i = 0;
    const len = line.length;

    while (i < len) {
      const ch = line[i];
      const rest = line.slice(i);

      if (rest.startsWith('<?php') || rest.startsWith('<?=') || rest.startsWith('?>')) {
        const tag = rest.startsWith('<?php') ? '<?php' : (rest.startsWith('<?=') ? '<?=' : '?>');
        out += `<span class="tok-tag">${escapeHtml(tag)}</span>`;
        i += tag.length;
        continue;
      }

      if (rest.startsWith('//') || ch === '#') {
        const isMagic = /^(\/\/\s*\?|#\s*\?)/.test(rest.trim());
        out += `<span class="${isMagic ? 'tok-magic' : 'tok-cmt'}">${escapeHtml(rest)}</span>`;
        break;
      }

      if (rest.startsWith('/*')) {
        const endIdx = rest.indexOf('*/', 2);
        const seg = endIdx === -1 ? rest : rest.slice(0, endIdx + 2);
        const isMagic = /^\/\*\s*\?\s*\*\/$/.test(seg.trim());
        out += `<span class="${isMagic ? 'tok-magic' : 'tok-cmt'}">${escapeHtml(seg)}</span>`;
        i += seg.length;
        continue;
      }

      if (ch === "'" || ch === '"') {
        const quote = ch;
        let j = i + 1;
        while (j < len) {
          if (line[j] === '\\') { j += 2; continue; }
          if (line[j] === quote) { j++; break; }
          j++;
        }
        out += `<span class="tok-str">${escapeHtml(line.slice(i, j))}</span>`;
        i = j;
        continue;
      }

      if (ch === '$' && /[a-zA-Z_]/.test(line[i + 1] || '')) {
        let j = i + 1;
        while (j < len && /[a-zA-Z0-9_]/.test(line[j])) j++;
        out += `<span class="tok-var">${escapeHtml(line.slice(i, j))}</span>`;
        i = j;
        continue;
      }

      if (/[0-9]/.test(ch) && (i === 0 || !/[a-zA-Z_$]/.test(line[i - 1]))) {
        let j = i;
        while (j < len && /[0-9._xXbBoOa-fA-F]/.test(line[j])) j++;
        out += `<span class="tok-num">${escapeHtml(line.slice(i, j))}</span>`;
        i = j;
        continue;
      }

      if (/[a-zA-Z_]/.test(ch)) {
        let j = i;
        while (j < len && /[a-zA-Z0-9_]/.test(line[j])) j++;
        const word = line.slice(i, j);
        const lower = word.toLowerCase();
        const nextChar = line[j] || '';

        if (PHP_KEYWORDS.has(lower)) {
          out += `<span class="tok-kw">${escapeHtml(word)}</span>`;
        } else if (/^[A-Z]/.test(word)) {
          out += `<span class="tok-cls">${escapeHtml(word)}</span>`;
        } else if (nextChar === '(') {
          out += `<span class="tok-fn">${escapeHtml(word)}</span>`;
        } else {
          out += escapeHtml(word);
        }
        i = j;
        continue;
      }

      out += escapeHtml(ch);
      i++;
    }

    return out;
  }

  function formatCompactPreview(val) {
    if (val === null) return 'null';
    if (typeof val === 'boolean') return val ? 'true' : 'false';
    if (typeof val === 'number') return String(val);
    if (typeof val === 'string') {
      const s = val.length > 56 ? val.slice(0, 56) + '…' : val;
      return JSON.stringify(s);
    }
    if (typeof val === 'object') {
      switch (val.__type) {
        case 'array': return `array(${val.count})`;
        case 'eloquent_model': return `${shortClass(val.class)} #${val.key ?? '?'}`;
        case 'collection': return `Collection(${val.count})`;
        case 'datetime': return val.formatted || val.iso;
        case 'enum': return `${shortClass(val.class)}::${val.name}`;
        case 'object': return val.string_preview ? `${shortClass(val.class)}("${val.string_preview}")` : `${shortClass(val.class)} {…}`;
        default: return JSON.stringify(val).slice(0, 56);
      }
    }
    return String(val);
  }

  // ---------------------------------------------------------------------------
  // Monaco Editor (VS Code Engine — Offline, Zero-Build)
  // ---------------------------------------------------------------------------
  let monacoEditor = null;
  let monacoApi = null;
  let monacoDecorationIds = [];
  let monacoSilentChange = false;

  function getEditorValue() {
    return monacoEditor ? monacoEditor.getValue() : els.codeInput.value;
  }

  function setEditorValue(val, resetScroll = false) {
    const str = String(val ?? '');
    if (monacoEditor) {
      monacoSilentChange = true;
      monacoEditor.setValue(str);
      if (resetScroll) {
        monacoEditor.setScrollTop(0);
        monacoEditor.setScrollLeft(0);
        monacoEditor.setPosition({ lineNumber: 1, column: 1 });
      }
      monacoSilentChange = false;
    } else {
      els.codeInput.value = str;
      if (resetScroll && els.codeCanvas) {
        els.codeCanvas.scrollTop = 0;
        els.codeCanvas.scrollLeft = 0;
      }
    }
  }

  function getCursorOffset() {
    if (monacoEditor) {
      const model = monacoEditor.getModel();
      const pos = monacoEditor.getPosition();
      return (model && pos) ? model.getOffsetAt(pos) : 0;
    }
    return els.codeInput.selectionStart || 0;
  }

  function getSelectionOffsets() {
    if (monacoEditor) {
      const model = monacoEditor.getModel();
      const sel = monacoEditor.getSelection();
      if (model && sel) {
        return [
          model.getOffsetAt({ lineNumber: sel.startLineNumber, column: sel.startColumn }),
          model.getOffsetAt({ lineNumber: sel.endLineNumber, column: sel.endColumn })
        ];
      }
      return [0, 0];
    }
    const s = els.codeInput.selectionStart || 0;
    return [s, els.codeInput.selectionEnd || s];
  }

  function setSelectionOffsets(start, end = start) {
    if (monacoEditor) {
      const model = monacoEditor.getModel();
      if (!model) return;
      const p1 = model.getPositionAt(start);
      const p2 = model.getPositionAt(end);
      monacoEditor.setSelection({
        startLineNumber: p1.lineNumber,
        startColumn: p1.column,
        endLineNumber: p2.lineNumber,
        endColumn: p2.column
      });
    } else {
      els.codeInput.setSelectionRange(start, end);
    }
  }

  function focusEditor() {
    if (monacoEditor) {
      monacoEditor.focus();
    } else {
      els.codeInput.focus({ preventScroll: true });
    }
  }

  function registerBetterPhpLanguage(monaco) {
    monaco.languages.register({ id: 'bt-php', extensions: ['.php'], aliases: ['PHP', 'php'] });

    monaco.languages.setLanguageConfiguration('bt-php', {
      comments: {
        lineComment: '//',
        blockComment: ['/*', '*/']
      },
      brackets: [
        ['{', '}'],
        ['[', ']'],
        ['(', ')']
      ],
      autoClosingPairs: [
        { open: '{', close: '}' },
        { open: '[', close: ']' },
        { open: '(', close: ')' },
        { open: '"', close: '"', notIn: ['string'] },
        { open: "'", close: "'", notIn: ['string', 'comment'] }
      ],
      surroundingPairs: [
        { open: '{', close: '}' },
        { open: '[', close: ']' },
        { open: '(', close: ')' },
        { open: '"', close: '"' },
        { open: "'", close: "'" }
      ],
      indentationRules: {
        increaseIndentPattern: /^.*(\{|\[|\()\s*$/,
        decreaseIndentPattern: /^\s*(\}|\]|\))/
      }
    });

    monaco.languages.setMonarchTokensProvider('bt-php', {
      defaultToken: '',
      tokenPostfix: '.php',
      keywords: [
        'abstract', 'and', 'array', 'as', 'break', 'callable', 'case', 'catch', 'class', 'clone',
        'const', 'continue', 'declare', 'default', 'die', 'do', 'echo', 'else', 'elseif', 'empty',
        'enddeclare', 'endfor', 'endforeach', 'endif', 'endswitch', 'endwhile', 'enum', 'eval',
        'exit', 'extends', 'final', 'finally', 'fn', 'for', 'foreach', 'function', 'global', 'goto',
        'if', 'implements', 'include', 'include_once', 'instanceof', 'insteadof', 'interface',
        'isset', 'list', 'match', 'namespace', 'new', 'or', 'print', 'private', 'protected',
        'public', 'readonly', 'require', 'require_once', 'return', 'static', 'switch', 'throw',
        'trait', 'try', 'unset', 'use', 'var', 'while', 'xor', 'yield', 'from',
        'true', 'false', 'null', 'self', 'parent', 'int', 'float', 'string', 'bool', 'void',
        'mixed', 'never', 'object', 'iterable'
      ],
      tokenizer: {
        root: [
          [/<\?(?:php|=)?|\?>/, 'metatag.php'],
          [/\/\/\s*\?.*$/, 'comment.magic'],
          [/#\s*\?.*$/, 'comment.magic'],
          [/\/\/.*$/, 'comment'],
          [/#\[/, { token: 'annotation', next: '@attribute' }],
          [/#.*$/, 'comment'],
          [/\/\*\s*\?\s*\*\//, 'comment.magic'],
          [/\/\*/, 'comment', '@blockComment'],

          // Single-quoted strings (no interpolation in PHP)
          [/'/, 'string', '@singleString'],

          // Double-quoted strings (full PHP interpolation support!)
          [/"/, 'string', '@doubleString'],

          // Variables
          [/\$[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*/, 'variable'],

          // Numbers
          [/\b0[xX][0-9a-fA-F_]+\b/, 'number.hex'],
          [/\b0[bB][01_]+\b/, 'number.binary'],
          [/\b\d[\d_]*(\.\d[\d_]*)?([eE][+-]?\d+)?\b/, 'number'],

          // Static / namespace class references (`User::`, `App\Models\User`)
          [/\\?[A-Z][a-zA-Z0-9_]*(?:\\[A-Z][a-zA-Z0-9_]*)*(?=\s*(?:::|\(|;|,|\)|\]|\|))/, 'type'],
          [/[A-Z][a-zA-Z0-9_]*/, 'type'],

          // Method calls (`->where(`) and function calls (`collect(`)
          [/([a-zA-Z_][a-zA-Z0-9_]*)(\s*)(?=\()/, [
            {
              cases: {
                '@keywords': 'keyword',
                '@default': 'entity.name.function'
              }
            },
            ''
          ]],

          // Keywords & identifiers
          [/[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*/, {
            cases: {
              '@keywords': 'keyword',
              '@default': 'identifier'
            }
          }],

          // Operators & punctuation
          [/->|\?->|::|=>|\?\?|\.\.\.|===|!==|==|!=|<=|>=|<=>|&&|\|\|/, 'operator'],
          [/[{}()\[\]]/, '@brackets'],
          [/[;,.?:+\-*/%=&|^~<>!@]/, 'delimiter']
        ],

        blockComment: [
          [/[^/*]+/, 'comment'],
          [/\*\//, 'comment', '@pop'],
          [/[/*]/, 'comment']
        ],

        attribute: [
          [/\]/, 'annotation', '@pop'],
          [/[^\]]+/, 'annotation']
        ],

        singleString: [
          [/\\[\\']/, 'string.escape'],
          [/'/, 'string', '@pop'],
          [/[^'\\]+/, 'string'],
          [/\\/, 'string']
        ],

        doubleString: [
          [/\\[nrtvf\\$"0-7xXuU]/, 'string.escape'],
          [/\{(?=\$)/, { token: 'delimiter.bracket', next: '@interpBrace' }],
          [/\$\{/, { token: 'delimiter.bracket', next: '@interpBrace' }],
          [/\$[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*/, 'variable'],
          [/"/, 'string', '@pop'],
          [/[^"\\${]+/, 'string'],
          [/[\\${]/, 'string']
        ],

        interpBrace: [
          [/\}/, 'delimiter.bracket', '@pop'],
          [/\$[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*/, 'variable'],
          [/->|\?->/, 'operator'],
          [/[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*(?=\s*\()/, 'entity.name.function'],
          [/[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*/, 'identifier'],
          [/\d+/, 'number'],
          [/'[^']*'/, 'string'],
          [/[\[\]()]/, '@brackets'],
          [/\s+/, '']
        ]
      }
    });

    monaco.editor.defineTheme('bt-dark', {
      base: 'vs-dark',
      inherit: true,
      rules: [
        { token: 'metatag.php', foreground: 'fb7185', fontStyle: 'bold' },
        { token: 'keyword', foreground: 'c678dd', fontStyle: 'medium' },
        { token: 'variable', foreground: '7dd3fc' },
        { token: 'string', foreground: '86efac' },
        { token: 'string.escape', foreground: 'fbbf24', fontStyle: 'bold' },
        { token: 'number', foreground: 'fbbf24' },
        { token: 'number.hex', foreground: 'fbbf24' },
        { token: 'number.binary', foreground: 'fbbf24' },
        { token: 'type', foreground: 'f9a8d4' },
        { token: 'entity.name.function', foreground: '60a5fa' },
        { token: 'comment', foreground: '687792', fontStyle: 'italic' },
        { token: 'comment.magic', foreground: '10b981', fontStyle: 'bold' },
        { token: 'annotation', foreground: 'fbbf24' },
        { token: 'operator', foreground: 'cbd5e1' },
        { token: 'delimiter.bracket', foreground: 'fbbf24', fontStyle: 'bold' }
      ],
      colors: {
        'editor.background': '#161b26',
        'editor.foreground': '#f1f5f9',
        'editor.lineHighlightBackground': '#1e2636',
        'editor.lineHighlightBorder': '#00000000',
        'editorLineNumber.foreground': '#596780',
        'editorLineNumber.activeForeground': '#cbd5e1',
        'editorGutter.background': '#131722',
        'editorCursor.foreground': '#6366f1',
        'editor.selectionBackground': '#6366f138',
        'editor.inactiveSelectionBackground': '#6366f120',
        'editorBracketMatch.background': '#6366f130',
        'editorBracketMatch.border': '#6366f188',
        'editorWidget.background': '#1c2230',
        'editorWidget.border': '#344059',
        'input.background': '#131722',
        'input.border': '#344059'
      }
    });

    monaco.editor.defineTheme('bt-light', {
      base: 'vs',
      inherit: true,
      rules: [
        { token: 'metatag.php', foreground: 'e11d48', fontStyle: 'bold' },
        { token: 'keyword', foreground: '7e22ce', fontStyle: 'medium' },
        { token: 'variable', foreground: '0369a1' },
        { token: 'string', foreground: '15803d' },
        { token: 'string.escape', foreground: 'b45309', fontStyle: 'bold' },
        { token: 'number', foreground: 'b45309' },
        { token: 'type', foreground: 'be185d' },
        { token: 'entity.name.function', foreground: '1d4ed8' },
        { token: 'comment', foreground: '64748b', fontStyle: 'italic' },
        { token: 'comment.magic', foreground: '059669', fontStyle: 'bold' },
        { token: 'annotation', foreground: 'd97706' },
        { token: 'operator', foreground: '334155' },
        { token: 'delimiter.bracket', foreground: 'b45309', fontStyle: 'bold' }
      ],
      colors: {
        'editor.background': '#ffffff',
        'editor.foreground': '#0f172a',
        'editor.lineHighlightBackground': '#f1f5f9',
        'editor.lineHighlightBorder': '#00000000',
        'editorLineNumber.foreground': '#94a3b8',
        'editorLineNumber.activeForeground': '#334155',
        'editorGutter.background': '#f8fafc',
        'editorCursor.foreground': '#4f46e5',
        'editor.selectionBackground': '#4f46e524',
        'editorBracketMatch.background': '#4f46e51c',
        'editorBracketMatch.border': '#4f46e570',
        'editorWidget.background': '#ffffff',
        'editorWidget.border': '#cbd5e1'
      }
    });
  }

  function initMonacoEditor() {
    return new Promise((resolve) => {
      if (typeof window.require !== 'function' || !els.monacoContainer || !els.editorStage) {
        resolve();
        return;
      }

      window.MonacoEnvironment = {
        getWorkerUrl: () => '/assets/vendor/monaco/vs/base/worker/workerMain.js'
      };

      window.require.config({
        paths: { vs: '/assets/vendor/monaco/vs' }
      });

      window.require(['vs/editor/editor.main'], (monaco) => {
        monacoApi = monaco;
        registerBetterPhpLanguage(monaco);

        const isDark = (state.preferences.theme || 'dark') === 'dark';
        const fs = Math.max(12, Math.min(22, Number(state.preferences.fontSize || 15)));

        monacoEditor = monaco.editor.create(els.monacoContainer, {
          value: '',
          language: 'bt-php',
          theme: isDark ? 'bt-dark' : 'bt-light',
          automaticLayout: true,
          fontFamily: 'ui-monospace, "SF Mono", "JetBrains Mono", Menlo, Monaco, Consolas, monospace',
          fontSize: fs,
          lineHeight: Math.round(fs * 1.6),
          fontLigatures: true,
          tabSize: 4,
          insertSpaces: true,
          minimap: { enabled: false },
          scrollBeyondLastLine: false,
          renderLineHighlight: 'all',
          bracketPairColorization: { enabled: true },
          autoClosingBrackets: 'always',
          autoClosingQuotes: 'always',
          folding: true,
          glyphMargin: false,
          lineNumbersMinChars: 3,
          padding: { top: 14, bottom: 14 },
          smoothScrolling: true,
          cursorSmoothCaretAnimation: 'on',
          cursorBlinking: 'smooth',
          quickSuggestions: false,
          suggestOnTriggerCharacters: false,
          wordBasedSuggestions: 'off',
          overviewRulerBorder: false,
          hideCursorInOverviewRuler: true
        });

        els.editorStage.classList.add('monaco-enabled');

        const acOpen = () => els.acPopup.style.display !== 'none' && state.acItems.length > 0;

        // Run code: Cmd+Enter / Ctrl+Enter
        monacoEditor.addCommand(monaco.KeyMod.CtrlCmd | monaco.KeyCode.Enter, () => {
          closeAutocomplete();
          executeCode(false);
        });

        // Open Command Palette: Cmd+K / Ctrl+K (override Monaco's chord prefix)
        monacoEditor.addCommand(monaco.KeyMod.CtrlCmd | monaco.KeyCode.KeyK, () => {
          closeAutocomplete();
          openPalette();
        });

        // Trigger IntelliSense: Cmd+I, Alt+Space, Ctrl+Space
        monacoEditor.addCommand(monaco.KeyMod.CtrlCmd | monaco.KeyCode.KeyI, () => triggerAutocomplete(true));
        monacoEditor.addCommand(monaco.KeyMod.Alt | monaco.KeyCode.Space, () => triggerAutocomplete(true));
        monacoEditor.addCommand(monaco.KeyMod.WinCtrl | monaco.KeyCode.Space, () => triggerAutocomplete(true));

        // Intercept navigation keys when Better Tinker's autocomplete popup is visible
        monacoEditor.onKeyDown((e) => {
          if (acOpen()) {
            if (e.keyCode === monaco.KeyCode.DownArrow) {
              e.preventDefault();
              e.stopPropagation();
              state.acIndex = (state.acIndex + 1) % state.acItems.length;
              renderAutocompletePopup();
              return;
            }
            if (e.keyCode === monaco.KeyCode.UpArrow) {
              e.preventDefault();
              e.stopPropagation();
              state.acIndex = (state.acIndex - 1 + state.acItems.length) % state.acItems.length;
              renderAutocompletePopup();
              return;
            }
            if (e.keyCode === monaco.KeyCode.Enter || e.keyCode === monaco.KeyCode.Tab) {
              e.preventDefault();
              e.stopPropagation();
              acceptAutocomplete();
              return;
            }
            if (e.keyCode === monaco.KeyCode.Escape) {
              e.preventDefault();
              e.stopPropagation();
              closeAutocomplete();
              return;
            }
          }
        });

        monacoEditor.onDidChangeModelContent(() => {
          if (monacoSilentChange) return;
          onEditorChanged();
          triggerAutocomplete(false);
        });

        monacoEditor.onDidChangeCursorPosition(() => {
          updateCursorStatus();
        });

        monacoEditor.onMouseDown(() => {
          closeAutocomplete();
        });

        monacoEditor.onDidScrollChange(() => {
          if (acOpen()) closeAutocomplete();
        });

        resolve();
      }, () => {
        resolve();
      });
    });
  }

  function syncCanvasDimensions() {
    if (monacoEditor) {
      monacoEditor.layout();
      return;
    }
    if (!els.codeCanvas || !els.highlightLayer || !els.codeInput) return;
    const targetW = Math.max(els.codeCanvas.clientWidth, els.highlightLayer.offsetWidth);
    const targetH = Math.max(els.codeCanvas.clientHeight, els.highlightLayer.offsetHeight);
    els.codeInput.style.width = `${targetW}px`;
    els.codeInput.style.height = `${targetH}px`;
  }

  function renderEditorOverlay() {
    if (monacoEditor && monacoApi) {
      const model = monacoEditor.getModel();
      if (!model) return;
      const decorations = [];
      const lineCount = model.getLineCount();

      for (let lineNum = 1; lineNum <= lineCount; lineNum++) {
        const rawLine = model.getLineContent(lineNum) || '';
        const rawTrimmed = rawLine.trim();

        if (state.errorLine === lineNum) {
          decorations.push({
            range: new monacoApi.Range(lineNum, 1, lineNum, 1),
            options: {
              isWholeLine: true,
              className: 'bt-monaco-error-line',
              linesDecorationsClassName: 'bt-monaco-error-gutter'
            }
          });
        }

        const candidateMagic = state.magicByLine[lineNum];
        const hasMagicComment = /(\/\/\s*\?|#\s*\?|\/\*\s*\?\s*\*\/)/.test(rawTrimmed);
        const magic = (candidateMagic && hasMagicComment && candidateMagic.sourceText === rawTrimmed)
          ? candidateMagic
          : null;

        if (magic && Array.isArray(magic.values) && magic.values.length > 0) {
          const lastVal = magic.values[magic.values.length - 1];
          const hits = magic.hits > 1 ? ` ×${magic.hits}` : '';
          const colEnd = rawLine.length + 1;
          decorations.push({
            range: new monacoApi.Range(lineNum, 1, lineNum, colEnd),
            options: {
              showIfCollapsed: true,
              after: {
                content: ` → ${formatCompactPreview(lastVal)}${hits}`,
                inlineClassName: 'bt-monaco-magic-inline'
              },
              linesDecorationsClassName: state.errorLine !== lineNum ? 'bt-monaco-magic-gutter' : undefined
            }
          });
        }
      }

      monacoDecorationIds = monacoEditor.deltaDecorations(monacoDecorationIds, decorations);
      return;
    }

    const lines = els.codeInput.value.split('\n');
    const htmlLines = [];
    const gutterLines = [];

    for (let idx = 0; idx < lines.length; idx++) {
      const lineNum = idx + 1;
      const rawLine = lines[idx];
      const rawTrimmed = rawLine.trim();
      let highlighted = highlightPhpLine(rawLine);

      const candidateMagic = state.magicByLine[lineNum];
      const hasMagicComment = /(\/\/\s*\?|#\s*\?|\/\*\s*\?\s*\*\/)/.test(rawTrimmed);
      const magic = (candidateMagic && hasMagicComment && candidateMagic.sourceText === rawTrimmed)
        ? candidateMagic
        : null;

      const isErr = state.errorLine === lineNum;
      const isActive = state.activeCursorLine === lineNum;

      if (magic && Array.isArray(magic.values) && magic.values.length > 0) {
        const lastVal = magic.values[magic.values.length - 1];
        const hits = magic.hits > 1 ? ` ×${magic.hits}` : '';
        const text = `→ ${formatCompactPreview(lastVal)}${hits}`;
        highlighted += `<span class="bt-magic-inline-decoration">${escapeHtml(text)}</span>`;
      }

      htmlLines.push(highlighted);

      const cls = ['gutter-line'];
      if (isErr) cls.push('err-line');
      else if (magic) cls.push('magic-line');
      if (isActive) cls.push('active-line');
      gutterLines.push(`<div class="${cls.join(' ')}">${lineNum}</div>`);
    }

    els.highlightCode.innerHTML = htmlLines.join('\n') + '\n';
    els.lineGutter.innerHTML = `<div class="gutter-track">${gutterLines.join('')}</div>`;
    syncCanvasDimensions();
    syncEditorScroll();
  }

  function syncEditorScroll() {
    if (monacoEditor || !els.codeCanvas) return;
    const sTop = els.codeCanvas.scrollTop;
    const sLeft = els.codeCanvas.scrollLeft;
    const lh = lineHeightPx();

    const gutterTrack = els.lineGutter.firstElementChild;
    if (gutterTrack) {
      gutterTrack.style.transform = `translateY(${-sTop}px)`;
    }
    els.lineGutter.classList.toggle('is-scrolled', sLeft > 2);

    if (els.activeLineBar) {
      const activeTop = 16 + (Math.max(1, state.activeCursorLine) - 1) * lh - sTop;
      els.activeLineBar.style.transform = `translateY(${activeTop}px)`;
      els.activeLineBar.style.display = state.errorLine === state.activeCursorLine ? 'none' : 'block';
    }

    if (els.errorLineBar) {
      if (state.errorLine) {
        const errTop = 16 + (state.errorLine - 1) * lh - sTop;
        els.errorLineBar.style.transform = `translateY(${errTop}px)`;
        els.errorLineBar.style.display = 'block';
      } else {
        els.errorLineBar.style.display = 'none';
      }
    }
  }

  function ensureCaretVisible() {
    if (monacoEditor) {
      const pos = monacoEditor.getPosition();
      if (pos) monacoEditor.revealPositionInCenterIfOutsideViewport(pos);
      return;
    }
    if (!els.codeCanvas) return;
    const pos = els.codeInput.selectionEnd ?? els.codeInput.selectionStart ?? 0;
    const before = els.codeInput.value.slice(0, pos);
    const lines = before.split('\n');
    const lineIdx = lines.length - 1;
    const colStr = (lines[lineIdx] || '').replace(/\t/g, '    ');

    const lh = lineHeightPx();
    const cw = charWidthPx();
    const caretX = 16 + colStr.length * cw;
    const caretY = 16 + lineIdx * lh;

    const viewW = els.codeCanvas.clientWidth;
    const viewH = els.codeCanvas.clientHeight;

    if (caretX + 48 > els.codeCanvas.scrollLeft + viewW) {
      els.codeCanvas.scrollLeft = caretX + 72 - viewW;
    } else if (caretX - 16 < els.codeCanvas.scrollLeft) {
      els.codeCanvas.scrollLeft = Math.max(0, caretX - 24);
    }

    if (caretY + lh + 20 > els.codeCanvas.scrollTop + viewH) {
      els.codeCanvas.scrollTop = caretY + lh + 28 - viewH;
    } else if (caretY - 16 < els.codeCanvas.scrollTop) {
      els.codeCanvas.scrollTop = Math.max(0, caretY - 16);
    }
  }

  function updateCursorStatus() {
    if (monacoEditor) {
      const pos = monacoEditor.getPosition();
      if (pos) {
        els.cursorPosLabel.textContent = `Ln ${pos.lineNumber}, Col ${pos.column}`;
        state.activeCursorLine = pos.lineNumber;
      }
      return;
    }
    const pos = els.codeInput.selectionStart || 0;
    const lines = els.codeInput.value.slice(0, pos).split('\n');
    const nextLine = lines.length;
    els.cursorPosLabel.textContent = `Ln ${nextLine}, Col ${lines[lines.length - 1].length + 1}`;
    if (state.activeCursorLine !== nextLine) {
      state.activeCursorLine = nextLine;
      renderEditorOverlay();
    } else {
      syncEditorScroll();
    }
  }

  function jumpToEditorLine(lineNumber) {
    if (monacoEditor) {
      const model = monacoEditor.getModel();
      if (!model) return;
      const ln = Math.max(1, Math.min(model.getLineCount(), lineNumber));
      const maxCol = model.getLineMaxColumn(ln);
      monacoEditor.focus();
      monacoEditor.setSelection({
        startLineNumber: ln,
        startColumn: 1,
        endLineNumber: ln,
        endColumn: maxCol
      });
      monacoEditor.revealLineInCenter(ln);
      state.activeCursorLine = ln;
      updateCursorStatus();
      return;
    }
    const lines = els.codeInput.value.split('\n');
    const idx = Math.max(0, Math.min(lines.length - 1, lineNumber - 1));
    let offset = 0;
    for (let i = 0; i < idx; i++) offset += lines[i].length + 1;
    els.codeInput.focus({ preventScroll: true });
    els.codeInput.setSelectionRange(offset, offset + lines[idx].length);
    if (els.codeCanvas) {
      els.codeCanvas.scrollTop = Math.max(0, (idx - 3) * lineHeightPx());
      els.codeCanvas.scrollLeft = 0;
    }
    state.activeCursorLine = idx + 1;
    renderEditorOverlay();
    updateCursorStatus();
  }

  // ---------------------------------------------------------------------------
  // VS Code Style Command Palette (Cmd + K)
  // ---------------------------------------------------------------------------
  function buildPaletteCommands() {
    const cmds = [
      { title: 'Run Code', sub: '⌘ + Enter', run: () => executeCode(false) },
      { title: 'Switch Execution Environment (Local / Docker)', sub: 'Environment', run: () => openEnvModal() },
      { title: 'New Scratchpad Tab', sub: 'Tabs', run: () => addTab() },
      {
        title: `Toggle Safe DB Rollback (${state.preferences.rollbackTransaction ? 'Currently ON' : 'Currently OFF'})`,
        sub: 'Safety',
        run: () => els.btnRollbackToggle.click()
      },
      {
        title: `Toggle Live Auto-Run (${state.preferences.autoRun ? 'Currently ON' : 'Currently OFF'})`,
        sub: 'Execution',
        run: () => els.btnAutoRunToggle.click()
      },
      {
        title: `Switch Split Orientation (${state.preferences.splitDirection === 'vertical' ? 'Side-by-Side' : 'Stacked Top/Bottom'})`,
        sub: 'View',
        run: () => els.btnSplitToggle.click()
      },
      {
        title: `Switch Theme (${state.preferences.theme === 'dark' ? 'Light Mode' : 'Dark Mode'})`,
        sub: 'Appearance',
        run: () => els.btnToggleTheme.click()
      },
      { title: 'Insert Magic Comment (//?) on Current Line', sub: 'Editor', run: () => els.btnInsertMagic.click() },
      { title: 'Save Current Code as Snippet', sub: 'Snippets', run: () => els.btnSaveSnippet.click() },
      { title: 'Open Snippets & Execution History', sub: 'Library', run: () => els.btnLibraryToggle.click() },
      { title: 'Refresh Project Models & IntelliSense', sub: 'Laravel', run: () => refreshIntrospection(true) },
      { title: 'Clear Output Panel', sub: 'Output', run: () => clearOutput() }
    ];

    for (const r of (window.BETTER_TINKER_RECIPES || [])) {
      cmds.push({
        title: `Recipe: ${r.title}`,
        sub: r.category || 'Snippet',
        run: () => addTab(r.title, r.code)
      });
    }

    return cmds;
  }

  function openPalette() {
    els.paletteInput.value = '';
    els.paletteModal.style.display = 'flex';
    state.paletteIndex = 0;
    filterPalette();
    els.paletteInput.focus();
  }

  function closePalette() {
    els.paletteModal.style.display = 'none';
    els.codeInput.focus({ preventScroll: true });
  }

  function filterPalette() {
    const q = els.paletteInput.value.trim().toLowerCase();
    state.paletteItems = buildPaletteCommands().filter((c) =>
      !q || `${c.title} ${c.sub}`.toLowerCase().includes(q)
    );
    state.paletteIndex = 0;
    renderPaletteList();
  }

  function renderPaletteList() {
    if (!state.paletteItems.length) {
      els.paletteList.innerHTML = `<div style="padding:14px;text-align:center;color:var(--fg-muted);">No matching commands</div>`;
      return;
    }
    els.paletteList.innerHTML = state.paletteItems.map((item, idx) => `
      <div class="palette-item ${idx === state.paletteIndex ? 'selected' : ''}" data-idx="${idx}">
        <span>${escapeHtml(item.title)}</span>
        <span class="palette-item-sub">${escapeHtml(item.sub)}</span>
      </div>
    `).join('');

    els.paletteList.querySelector('.palette-item.selected')?.scrollIntoView({ block: 'nearest' });

    els.paletteList.querySelectorAll('.palette-item').forEach((el) => {
      el.addEventListener('click', () => {
        const item = state.paletteItems[Number(el.dataset.idx || 0)];
        closePalette();
        item?.run();
      });
    });
  }

  // ---------------------------------------------------------------------------
  // Smart Context-Aware PHP & Laravel IntelliSense
  // ---------------------------------------------------------------------------
  function triggerAutocomplete(force = false) {
    if (!window.BetterTinkerAutocomplete) return;
    const fullCode = getEditorValue();
    const pos = getCursorOffset();
    const result = window.BetterTinkerAutocomplete.getCompletions({
      fullCode,
      cursorOffset: pos,
      introspection: state.introspection,
      phpSymbols: state.phpSymbols,
      forceOpen: force
    });

    if (!result || !Array.isArray(result.items) || result.items.length === 0) {
      closeAutocomplete();
      return;
    }

    state.acItems = result.items;
    state.acIndex = 0;
    state.acReplaceRange = result.replaceRange;

    const popupEstHeight = Math.min(268, state.acItems.length * 31 + 12);
    let top = 24;
    let left = 24;

    if (monacoEditor && els.editorStage) {
      const model = monacoEditor.getModel();
      const stageRect = els.editorStage.getBoundingClientRect();
      const monacoRect = els.monacoContainer.getBoundingClientRect();
      const startPos = model ? model.getPositionAt(result.replaceRange[0]) : monacoEditor.getPosition();
      const vis = startPos ? monacoEditor.getScrolledVisiblePosition(startPos) : null;
      if (vis) {
        const offsetTop = monacoRect.top - stageRect.top;
        const offsetLeft = monacoRect.left - stageRect.left;
        const relTop = offsetTop + vis.top;
        const relBottom = relTop + vis.height;
        const relLeft = offsetLeft + vis.left;

        top = relBottom + 4;
        if (relBottom + popupEstHeight > stageRect.height && relTop - popupEstHeight - 4 >= 0) {
          top = relTop - popupEstHeight - 4;
        }
        left = Math.max(8, Math.min(Math.max(8, stageRect.width - 380), relLeft));
      }
    } else {
      const before = fullCode.slice(0, result.replaceRange[0]);
      const lines = before.split('\n');
      const lineIdx = lines.length - 1;
      const colLen = (lines[lineIdx] || '').replace(/\t/g, '    ').length;
      const lh = lineHeightPx();
      const cw = charWidthPx();

      const sTop = els.codeCanvas ? els.codeCanvas.scrollTop : 0;
      const sLeft = els.codeCanvas ? els.codeCanvas.scrollLeft : 0;
      const viewW = els.codeCanvas ? els.codeCanvas.clientWidth : els.codeInput.clientWidth;
      const viewH = els.codeCanvas ? els.codeCanvas.clientHeight : els.codeInput.clientHeight;

      const caretBottom = 16 + (lineIdx + 1) * lh;
      const caretTop = 16 + lineIdx * lh;

      top = caretBottom + 4;
      if (caretBottom + popupEstHeight > sTop + viewH && caretTop - popupEstHeight - 4 >= sTop) {
        top = caretTop - popupEstHeight - 4;
      }

      const rawLeft = 16 + colLen * cw;
      left = Math.max(sLeft + 8, Math.min(sLeft + Math.max(8, viewW - 380), rawLeft));
    }

    els.acPopup.style.top = `${top}px`;
    els.acPopup.style.left = `${left}px`;
    renderAutocompletePopup();
    els.acPopup.style.display = 'block';
  }

  function renderAutocompletePopup() {
    els.acPopup.innerHTML = state.acItems.map((it, idx) => {
      const kindSlug = String(it.kind || 'item').toLowerCase().replace(/[^a-z0-9]/g, '');
      return `
        <div class="ac-item ${idx === state.acIndex ? 'selected' : ''}" data-idx="${idx}">
          <div class="ac-main">
            <span class="ac-badge kind-${kindSlug}">${escapeHtml(it.kind || 'PHP')}</span>
            <span class="ac-label">${escapeHtml(it.label)}</span>
            ${it.sig ? `<span class="ac-sig">${escapeHtml(it.sig)}</span>` : ''}
          </div>
          <span class="ac-detail">${escapeHtml(it.detail || '')}</span>
        </div>
      `;
    }).join('');

    els.acPopup.querySelector('.ac-item.selected')?.scrollIntoView({ block: 'nearest' });

    els.acPopup.querySelectorAll('.ac-item').forEach((node) => {
      node.addEventListener('mousedown', (e) => {
        e.preventDefault();
        state.acIndex = Number(node.dataset.idx || 0);
        acceptAutocomplete();
      });
    });
  }

  function acceptAutocomplete() {
    const chosen = state.acItems[state.acIndex];
    if (!chosen || !state.acReplaceRange) return closeAutocomplete();

    let [start, end] = state.acReplaceRange;
    let v = getEditorValue();

    // Replace target token with completion insert text
    v = v.slice(0, start) + chosen.insert + v.slice(end);
    let cursor = start + chosen.insert.length - Number(chosen.cursorBack || 0);

    // Auto-import `use Namespace\Class;` right below `<?php` if needed
    if (chosen.autoUse) {
      const escapedFqcn = chosen.autoUse.replace(/\\/g, '\\\\');
      const usePattern = new RegExp(`^\\s*use\\s+\\\\?${escapedFqcn}\\s*;`, 'm');
      if (!usePattern.test(v)) {
        const phpTagMatch = v.match(/^\s*<\?php\b[^\n]*\n?/i);
        const useStmt = `use ${chosen.autoUse};\n`;
        if (phpTagMatch) {
          const insertPos = phpTagMatch[0].length;
          const prefixNeedsNewline = !phpTagMatch[0].endsWith('\n') ? '\n' : '';
          const fullUse = prefixNeedsNewline + useStmt;
          v = v.slice(0, insertPos) + fullUse + v.slice(insertPos);
          if (cursor >= insertPos) cursor += fullUse.length;
        } else {
          const header = `<?php\n\n${useStmt}\n`;
          v = header + v;
          cursor += header.length;
        }
      }
    }

    if (monacoEditor) {
      const model = monacoEditor.getModel();
      monacoSilentChange = true;
      if (model) {
        monacoEditor.pushUndoStop();
        monacoEditor.executeEdits('autocomplete', [{
          range: model.getFullModelRange(),
          text: v,
          forceMoveMarkers: true
        }]);
        monacoEditor.pushUndoStop();
      } else {
        monacoEditor.setValue(v);
      }
      monacoSilentChange = false;
      monacoEditor.focus();
      if (model) {
        monacoEditor.setPosition(model.getPositionAt(cursor));
      }
    } else {
      els.codeInput.value = v;
      els.codeInput.focus({ preventScroll: true });
      els.codeInput.setSelectionRange(cursor, cursor);
    }
    closeAutocomplete();
    onEditorChanged();
    ensureCaretVisible();

    // Immediately chain into inner completion if cursor landed inside `('')` or `::` or `->`
    const around = v.slice(Math.max(0, cursor - 2), cursor + 2);
    if (around.includes("''") || around.includes('""')) {
      setTimeout(() => triggerAutocomplete(false), 15);
    }
  }

  function closeAutocomplete() {
    els.acPopup.style.display = 'none';
    state.acItems = [];
    state.acReplaceRange = null;
  }

  // ---------------------------------------------------------------------------
  // Tabs & State
  // ---------------------------------------------------------------------------
  function getActiveTab() {
    return state.tabs.find((t) => t.id === state.activeTabId) || state.tabs[0];
  }

  function updateBreadcrumb() {
    const tab = getActiveTab();
    if (!tab) return;
    const slug = tab.title.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '') || 'scratch';
    els.activeFileLabel.textContent = `${slug}.php`;
  }

  function renderTabs() {
    els.scratchTabs.innerHTML = state.tabs.map((tab) => `
      <div class="tab-item ${tab.id === state.activeTabId ? 'active' : ''}" data-id="${escapeHtml(tab.id)}" title="${escapeHtml(tab.title)} (Double-click to rename)">
        <span class="tab-title">${escapeHtml(tab.title)}</span>
        ${state.tabs.length > 1 ? `<span class="tab-close" data-close="${escapeHtml(tab.id)}">×</span>` : ''}
      </div>
    `).join('');

    els.scratchTabs.querySelectorAll('.tab-item').forEach((el) => {
      const id = el.dataset.id;
      el.addEventListener('click', (e) => {
        if (e.target.dataset.close) return closeTab(e.target.dataset.close);
        switchTab(id);
      });
      el.addEventListener('dblclick', () => {
        const tab = state.tabs.find((t) => t.id === id);
        if (!tab) return;
        const name = prompt('Rename tab:', tab.title);
        if (name && name.trim()) {
          tab.title = name.trim();
          renderTabs();
          updateBreadcrumb();
          scheduleSave();
        }
      });
    });
    updateBreadcrumb();
  }

  function switchTab(id) {
    const cur = getActiveTab();
    if (cur) cur.code = getEditorValue();
    state.activeTabId = id;
    const next = getActiveTab();
    if (next) {
      setEditorValue(next.code || "<?php\n\n", true);
      state.magicByLine = {};
      state.errorLine = null;
      state.activeCursorLine = 1;
      renderEditorOverlay();
      renderTabs();
      scheduleSave();
    }
  }

  function addTab(title = null, code = null) {
    const cur = getActiveTab();
    if (cur) cur.code = getEditorValue();
    const id = 'tab-' + Date.now();
    state.tabs.push({
      id,
      title: title || `Scratch ${state.tabs.length + 1}`,
      code: code || "<?php\n\n"
    });
    state.activeTabId = id;
    setEditorValue(getActiveTab().code, true);
    state.magicByLine = {};
    state.errorLine = null;
    state.activeCursorLine = 1;
    renderTabs();
    renderEditorOverlay();
    focusEditor();
    scheduleSave();
  }

  function closeTab(id) {
    if (state.tabs.length <= 1) return;
    const idx = state.tabs.findIndex((t) => t.id === id);
    if (idx === -1) return;
    state.tabs.splice(idx, 1);
    if (state.activeTabId === id) {
      state.activeTabId = state.tabs[Math.max(0, idx - 1)].id;
      setEditorValue(getActiveTab().code, true);
    }
    renderTabs();
    renderEditorOverlay();
    scheduleSave();
  }

  function scheduleSave() {
    clearTimeout(saveTimer);
    saveTimer = setTimeout(async () => {
      const cur = getActiveTab();
      if (cur) cur.code = getEditorValue();
      await api('/api/state', 'POST', {
        tabs: state.tabs,
        activeTabId: state.activeTabId,
        savedSnippets: state.savedSnippets,
        preferences: state.preferences
      });
    }, 450);
  }

  // ---------------------------------------------------------------------------
  // Execution & Output Cards
  // ---------------------------------------------------------------------------
  async function executeCode(isAuto = false) {
    if (state.isRunning) {
      if (isAuto) pendingAutoRun = true;
      return;
    }
    if (!isAuto) pendingAutoRun = false;
    const code = getEditorValue();

    // Prevent executing empty PHP scripts (`<?php` + comments/whitespace only)
    if (isEffectivelyEmptyPhp(code)) {
      state.magicByLine = {};
      state.errorLine = null;
      renderEditorOverlay();
      if (!isAuto) {
        state.lastResult = null;
        els.telemetryBar.style.display = 'none';
        els.badgeQueries.style.display = 'none';
        els.resultContent.innerHTML = `
          <div class="empty-placeholder">
            <div class="empty-heading">Nothing to evaluate</div>
            <div class="empty-sub">Write a PHP expression or Laravel query first, then press <code>⌘ + Enter</code>.</div>
          </div>
        `;
        showToast('Write some PHP code first');
      }
      return;
    }

    state.isRunning = true;
    els.btnRun.classList.add('running');
    els.runIconPlay.style.display = 'none';
    els.runSpinner.style.display = 'inline-block';

    try {
      const res = await api('/api/execute', 'POST', {
        code,
        driver: state.preferences.driver,
        projectPath: state.preferences.projectPath,
        phpBinary: state.preferences.phpBinary,
        dockerContainer: state.preferences.dockerContainer,
        dockerWorkdir: state.preferences.dockerWorkdir,
        rollback: state.preferences.rollbackTransaction,
        recordHistory: !isAuto
      });

      if (res.is_empty) {
        state.magicByLine = {};
        state.errorLine = null;
        renderEditorOverlay();
        return;
      }

      const executedLines = code.split('\n');
      state.lastResult = res;
      state.magicByLine = {};
      for (const m of (res.magic || [])) {
        state.magicByLine[m.line] = {
          ...m,
          sourceText: (executedLines[m.line - 1] || '').trim()
        };
      }
      state.errorLine = res.exception ? Number(res.exception.line || 1) : null;

      renderEditorOverlay();
      renderOutput(res);

      if (!isAuto && !isEffectivelyEmptyPhp(code)) {
        const targetLabel = currentTargetShortName();
        if (state.history[0]?.code === code && state.history[0].targetLabel === targetLabel) {
          state.history.shift();
        }
        state.history.unshift({
          id: 'hist-' + Date.now(),
          timestamp: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' }),
          targetLabel,
          ok: Boolean(res.ok),
          exec_ms: res.meta?.exec_ms ?? 0,
          query_count: res.meta?.query_count ?? 0,
          code
        });
        state.history = state.history.slice(0, 100);
        if (state.librarySubTab === 'history' && els.libraryDrawer.style.display !== 'none') {
          renderLibraryDrawer();
        }
      }
    } catch (err) {
      showToast(err && err.message ? err.message : 'Failed to reach local runner');
    } finally {
      state.isRunning = false;
      els.btnRun.classList.remove('running');
      els.runIconPlay.style.display = 'inline';
      els.runSpinner.style.display = 'none';
      if (pendingAutoRun && state.preferences.autoRun) {
        pendingAutoRun = false;
        executeCode(true);
      }
    }
  }

  function clearOutput() {
    state.lastResult = null;
    state.magicByLine = {};
    state.errorLine = null;
    els.telemetryBar.style.display = 'none';
    els.badgeQueries.style.display = 'none';
    els.resultContent.innerHTML = `
      <div class="empty-placeholder">
        <div class="empty-heading">Output cleared</div>
        <div class="empty-sub">Press Cmd + Enter to evaluate again.</div>
      </div>
    `;
    renderEditorOverlay();
  }

  function renderOutput(res) {
    const meta = res.meta || {};
    els.telemetryBar.style.display = 'flex';
    els.telemetryRollback.style.display = meta.tx_rolled_back ? 'inline-block' : 'none';
    els.telemetryStats.textContent = `${meta.exec_ms ?? 0} ms · ${meta.memory_mb ?? 0} MB`;

    const qCount = (res.queries || []).length;
    const dupCount = meta.duplicate_query_count || 0;
    els.badgeQueries.style.display = qCount > 0 ? 'inline-block' : 'none';
    els.badgeQueries.textContent = String(qCount);
    els.badgeQueries.className = `tab-counter ${dupCount > 0 ? 'warn' : ''}`;

    const blocks = [];

    if (meta.boot_error) {
      blocks.push(`<div class="warn-strip">Bootstrap warning: ${escapeHtml(meta.boot_error)}</div>`);
    }

    if (res.exception) {
      const ex = res.exception;
      const traceRows = (ex.trace || []).map((t) =>
        `<div>${escapeHtml(t.call || '')} <span class="val-null">${escapeHtml(t.file)}:${t.line}</span></div>`
      ).join('');

      blocks.push(`
        <div class="err-block">
          <div class="err-head">
            <span class="err-class">${escapeHtml(ex.class || 'Error')}</span>
            <button class="jump-pill" data-jump="${ex.line || 1}" type="button">Line ${ex.line || 1}</button>
          </div>
          <div class="err-msg">${escapeHtml(ex.message || '')}</div>
          ${traceRows ? `<div class="err-trace">${traceRows}</div>` : ''}
        </div>
      `);
    }

    if (res.stdout && String(res.stdout).trim() !== '') {
      blocks.push(`
        <div class="out-block">
          <div class="out-label-row"><span class="out-label">Console Output (echo / print)</span></div>
          <pre class="out-mono stdout-pre">${escapeHtml(res.stdout)}</pre>
        </div>
      `);
    }

    if (Array.isArray(res.dumps) && res.dumps.length > 0) {
      res.dumps.forEach((d) => {
        blocks.push(`
          <div class="out-block">
            <div class="out-label-row">
              <span class="out-label">Dump${d.line ? ` · Line ${d.line}` : ''}</span>
              ${d.line ? `<button class="jump-pill" data-jump="${d.line}" type="button">Line ${d.line}</button>` : ''}
            </div>
            <div class="out-mono tree-root">${renderValueTree(d.value, 0, true)}</div>
          </div>
        `);
      });
    }

    if (res.has_result && !(res.result === null && (res.stdout || (res.dumps && res.dumps.length)))) {
      blocks.push(`
        <div class="out-block">
          <div class="out-label-row"><span class="out-label">Return Value</span></div>
          <div class="out-mono tree-root">${renderValueTree(res.result, 0, true)}</div>
        </div>
      `);
    }

    els.resultContent.innerHTML = blocks.length > 0
      ? blocks.join('')
      : `<div class="empty-placeholder"><div class="empty-heading">Executed (${meta.exec_ms ?? 0} ms)</div><div class="empty-sub">Statement finished with no return value or console output.</div></div>`;

    els.resultContent.querySelectorAll('[data-jump]').forEach((b) => {
      b.addEventListener('click', () => jumpToEditorLine(Number(b.dataset.jump || 1)));
    });

    renderQueries(res.queries || [], meta);
  }

  function renderValueTree(val, depth = 0, openDefault = false) {
    if (val === null) return `<span class="val-null">null</span>`;
    if (typeof val === 'boolean') return `<span class="val-bool">${val ? 'true' : 'false'}</span>`;
    if (typeof val === 'number') return `<span class="val-number">${val}</span>`;
    if (typeof val === 'string') return `<span class="val-string">${escapeHtml(JSON.stringify(val))}</span>`;

    if (typeof val === 'object') {
      const openAttr = (openDefault || depth < 1) ? 'open' : '';

      if (val.__type === 'datetime') {
        return `<span class="val-class">${escapeHtml(shortClass(val.class))}</span> <span class="val-string">"${escapeHtml(val.formatted)}"</span> <span class="val-meta">${escapeHtml(val.timezone || '')}</span>`;
      }

      if (val.__type === 'enum') {
        const v = val.value !== null && val.value !== undefined ? ` = ${JSON.stringify(val.value)}` : '';
        return `<span class="val-class">${escapeHtml(val.class)}::${escapeHtml(val.name)}</span><span class="val-number">${escapeHtml(v)}</span>`;
      }

      if (val.__type === 'eloquent_model') {
        const attrs = Object.entries(val.attributes?.items || {});
        const rels = Object.entries(val.relations?.items || {});
        return `
          <details ${openAttr}>
            <summary class="tree-summary">
              <span class="tree-caret">▶</span>
              <span class="val-class">${escapeHtml(val.class)}</span>
              <span class="val-meta">#${escapeHtml(val.key ?? 'new')} · ${escapeHtml(val.table || '')}</span>
            </summary>
            <div class="tree-node">
              ${attrs.map(([k, v]) => `<div><span class="val-key">${escapeHtml(k)}</span>: ${renderValueTree(v, depth + 1, false)}</div>`).join('')}
              ${rels.map(([k, v]) => `<div><span class="val-class">${escapeHtml(k)}</span>: ${renderValueTree(v, depth + 1, false)}</div>`).join('')}
            </div>
          </details>
        `;
      }

      if (val.__type === 'collection' || val.__type === 'array') {
        const isCol = val.__type === 'collection';
        const entries = Object.entries(val.items || {});
        const label = isCol
          ? `<span class="val-class">${escapeHtml(shortClass(val.class))}</span> <span class="val-meta">(${val.count} items)</span>`
          : `<span class="val-meta">array(${val.count})</span>`;

        if (!entries.length) return `${label} <span class="val-null">[]</span>`;

        return `
          <details ${openAttr}>
            <summary class="tree-summary"><span class="tree-caret">▶</span> ${label}</summary>
            <div class="tree-node">
              ${entries.map(([k, v]) => `<div><span class="val-key">${escapeHtml(k)}</span> => ${renderValueTree(v, depth + 1, false)}</div>`).join('')}
              ${val.truncated ? `<div class="val-null">… ${val.count - entries.length} more</div>` : ''}
            </div>
          </details>
        `;
      }

      if (val.__type === 'object') {
        const entries = Object.entries(val.properties || {});
        return `
          <details ${openAttr}>
            <summary class="tree-summary">
              <span class="tree-caret">▶</span>
              <span class="val-class">${escapeHtml(val.class)}</span>
              ${val.string_preview ? `<span class="val-string">"${escapeHtml(val.string_preview)}"</span>` : ''}
            </summary>
            <div class="tree-node">
              ${entries.map(([k, v]) => `<div><span class="val-key">${escapeHtml(k)}</span>: ${renderValueTree(v, depth + 1, false)}</div>`).join('') || '<span class="val-null">{}</span>'}
            </div>
          </details>
        `;
      }

      return `<span>${escapeHtml(JSON.stringify(val))}</span>`;
    }

    return escapeHtml(String(val));
  }

  function renderQueries(queries, meta) {
    if (!queries.length) {
      els.queriesContent.innerHTML = `<div class="empty-placeholder"><div class="empty-heading">No SQL queries recorded</div><div class="empty-sub">Eloquent and DB queries will appear here with execution times.</div></div>`;
      return;
    }

    const warn = (meta.duplicate_query_count || 0) > 0
      ? `<div class="warn-strip">Potential N+1 detected: ${meta.duplicate_query_count} repeated queries (${meta.query_total_ms ?? 0} ms total)</div>`
      : '';

    els.queriesContent.innerHTML = warn + queries.map((q, i) => `
      <div class="sql-item">
        <div class="item-head">
          <span class="val-meta">#${i + 1} · ${escapeHtml(q.connection || 'default')}${q.is_duplicate ? ` · repeated ×${q.occurrences}` : ''}</span>
          <div style="display:flex;align-items:center;gap:8px;">
            <span class="mono-meta" style="color:${q.time_ms > 50 ? 'var(--amber)' : 'var(--emerald)'};font-weight:600;">${q.time_ms} ms</span>
            <button class="btn-ghost-sm btn-copy-sql" data-sql="${escapeHtml(q.interpolated_sql || q.sql)}" type="button">Copy SQL</button>
          </div>
        </div>
        <pre class="sql-code">${escapeHtml(q.interpolated_sql || q.sql)}</pre>
      </div>
    `).join('');

    els.queriesContent.querySelectorAll('.btn-copy-sql').forEach((b) => {
      b.addEventListener('click', () => {
        navigator.clipboard?.writeText(b.dataset.sql || '');
        showToast('SQL copied to clipboard');
      });
    });
  }

  // ---------------------------------------------------------------------------
  // Environment Selector & Introspection
  // ---------------------------------------------------------------------------
  function currentTargetShortName() {
    if (state.preferences.driver === 'docker') {
      return state.preferences.dockerContainer ? `Docker · ${state.preferences.dockerContainer}` : 'Docker';
    }
    if (state.preferences.projectPath) {
      return state.preferences.projectPath.split('/').filter(Boolean).pop() || state.preferences.projectPath;
    }
    return 'Playground';
  }

  function updateEnvPill() {
    const info = state.introspection;
    if (state.preferences.driver === 'docker') {
      els.envDot.className = 'status-dot docker';
      els.envLabel.textContent = state.preferences.dockerContainer
        ? `Docker · ${state.preferences.dockerContainer}${info.is_laravel ? ` (Laravel ${info.laravel_version})` : ''}`
        : 'Select Docker Container';
      return;
    }

    if (!state.preferences.projectPath) {
      const ver = state.phpBinaries[0]?.version ? state.phpBinaries[0].version.split('.').slice(0, 2).join('.') : '';
      els.envDot.className = 'status-dot';
      els.envLabel.textContent = `PHP ${ver} Playground`;
      return;
    }

    const name = currentTargetShortName();
    els.envDot.className = info.is_laravel ? 'status-dot laravel' : 'status-dot';
    els.envLabel.textContent = info.is_laravel
      ? `${name} · Laravel ${info.laravel_version}`
      : name;
  }

  async function refreshIntrospection(notify = false) {
    const isDocker = state.preferences.driver === 'docker';
    if ((isDocker && !state.preferences.dockerContainer) || (!isDocker && !state.preferences.projectPath)) {
      state.introspection = { is_laravel: false, models: [], enums: [], classes: [], facades: {}, tables: [], config_keys: [], routes: [], laravel_version: null };
      els.badgeModels.style.display = 'none';
      updateEnvPill();
      renderModelsPanel();
      return;
    }

    try {
      const info = await api('/api/introspect', 'POST', {
        driver: state.preferences.driver,
        projectPath: state.preferences.projectPath,
        phpBinary: state.preferences.phpBinary,
        dockerContainer: state.preferences.dockerContainer,
        dockerWorkdir: state.preferences.dockerWorkdir
      });
      state.introspection = info;
      const count = (info.models || []).length;
      els.badgeModels.style.display = count > 0 ? 'inline-block' : 'none';
      els.badgeModels.textContent = String(count);
      updateEnvPill();
      renderModelsPanel();
      if (notify) {
        showToast(`Indexed ${count} models, ${(info.enums || []).length} enums & ${(info.classes || []).length} classes`);
      }
    } catch (_) {
      updateEnvPill();
    }
  }

  function renderModelsPanel() {
    const models = state.introspection.models || [];
    const q = (els.modelSearchInput.value || '').trim().toLowerCase();

    if (!models.length) {
      els.modelsContent.innerHTML = `<div class="empty-placeholder"><div class="empty-heading">${state.introspection.is_laravel ? 'No models found in app/Models' : 'No Laravel project connected'}</div><div class="empty-sub">Click the environment selector in the top-left bar to connect a local folder or Docker container.</div></div>`;
      return;
    }

    const filtered = models.filter((m) =>
      !q || `${m.short} ${m.table} ${(m.columns || []).join(' ')} ${(m.relations || []).join(' ')}`.toLowerCase().includes(q)
    );

    els.modelsContent.innerHTML = filtered.map((m) => `
      <div class="model-item">
        <div class="item-head">
          <div>
            <span class="val-class">${escapeHtml(m.short)}</span>
            <span class="val-meta"> · ${escapeHtml(m.table || '')}</span>
          </div>
          <button class="btn-ghost-sm btn-query-model" data-model="${escapeHtml(m.short)}" type="button">+ Insert Query</button>
        </div>
        <div class="chip-wrap">
          ${(m.columns || []).map((c) => `<span class="schema-chip" data-ins="'${escapeHtml(c)}'">${escapeHtml(c)}</span>`).join('')}
          ${(m.relations || []).map((r) => `<span class="schema-chip rel" data-ins="->with('${escapeHtml(r)}')">${escapeHtml(r)}()</span>`).join('')}
        </div>
      </div>
    `).join('');

    els.modelsContent.querySelectorAll('.btn-query-model').forEach((b) => {
      b.addEventListener('click', () => {
        const m = b.dataset.model;
        insertAtCursor(`\n${m}::query()->latest()->limit(5)->get(); //?\n`);
      });
    });

    els.modelsContent.querySelectorAll('.schema-chip').forEach((c) => {
      c.addEventListener('click', () => insertAtCursor(c.dataset.ins || ''));
    });
  }

  function insertAtCursor(text) {
    if (monacoEditor && monacoApi) {
      const sel = monacoEditor.getSelection();
      if (sel) {
        monacoEditor.executeEdits('better-tinker', [{
          range: sel,
          text,
          forceMoveMarkers: true
        }]);
      }
      monacoEditor.focus();
      onEditorChanged();
      ensureCaretVisible();
      return;
    }
    const s = els.codeInput.selectionStart || els.codeInput.value.length;
    const e = els.codeInput.selectionEnd || s;
    const v = els.codeInput.value;
    els.codeInput.value = v.slice(0, s) + text + v.slice(e);
    els.codeInput.focus({ preventScroll: true });
    els.codeInput.setSelectionRange(s + text.length, s + text.length);
    onEditorChanged();
    ensureCaretVisible();
  }

  // ---------------------------------------------------------------------------
  // Environment Modal & Folder Picker
  // ---------------------------------------------------------------------------
  async function openEnvModal() {
    if (state.preferences.driver === 'docker') setEnvModalMode('docker');
    else if (state.preferences.projectPath) setEnvModalMode('local');
    else setEnvModalMode('playground');

    els.envModal.style.display = 'flex';
    if (state.envModalMode === 'local') {
      await browseToPath(state.preferences.projectPath || '');
    } else if (state.envModalMode === 'docker') {
      await refreshContainersList();
    }
  }

  function setEnvModalMode(mode) {
    state.envModalMode = mode;
    els.segModePlayground.classList.toggle('active', mode === 'playground');
    els.segModeLocal.classList.toggle('active', mode === 'local');
    els.segModeDocker.classList.toggle('active', mode === 'docker');

    els.sectionPhpBin.style.display = mode === 'docker' ? 'none' : 'flex';
    els.sectionLocalFolder.style.display = mode === 'local' ? 'flex' : 'none';
    els.sectionDocker.style.display = mode === 'docker' ? 'flex' : 'none';
  }

  async function browseToPath(targetPath, syncInput = true) {
    const res = await api('/api/fs/browse', 'POST', { path: targetPath });
    state.browserCurrentPath = res.current || targetPath || '/';
    state.browserParentPath = res.parent || null;

    if (syncInput) {
      els.manualPathInput.value = state.browserCurrentPath;
    }
    els.browserCurrentPath.textContent = state.browserCurrentPath;
    els.browserLaravelBadge.style.display = res.is_laravel ? 'inline-block' : 'none';

    els.folderShortcuts.innerHTML = (res.shortcuts || []).map((sc) =>
      `<button class="schema-chip sc-btn" data-path="${escapeHtml(sc.path)}" type="button">${escapeHtml(sc.label || sc.path)}</button>`
    ).join('');
    els.folderShortcuts.querySelectorAll('.sc-btn').forEach((b) => {
      b.addEventListener('click', () => browseToPath(b.dataset.path, true));
    });

    if (!res.ok && res.error) {
      els.browserDirList.innerHTML = `<div style="padding:24px 16px;text-align:center;color:var(--fg-muted);">${escapeHtml(res.error)}</div>`;
      return;
    }

    const folderSvg = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path></svg>';
    const dirs = res.directories || [];
    els.browserDirList.innerHTML = dirs.length
      ? dirs.map((d) => `
          <div class="dir-row" data-path="${escapeHtml(d.path)}">
            <span class="dir-row-left">${folderSvg}<span>${escapeHtml(d.name)}</span></span>
            ${d.is_laravel ? '<span class="badge-laravel">Laravel</span>' : ''}
          </div>
        `).join('')
      : `<div style="padding:28px 16px;text-align:center;color:var(--fg-muted);">${res.is_laravel ? 'Ready to connect this Laravel project folder.' : 'No subdirectories in this folder.'}</div>`;

    els.browserDirList.querySelectorAll('.dir-row').forEach((row) => {
      row.addEventListener('click', () => browseToPath(row.dataset.path, true));
      row.addEventListener('dblclick', () => applyLocalProject(row.dataset.path));
    });
  }

  async function applyLocalProject(path) {
    state.preferences.driver = 'local';
    state.preferences.projectPath = path;
    els.envModal.style.display = 'none';
    scheduleSave();
    await refreshIntrospection(true);
  }

  async function refreshContainersList() {
    const res = await api('/api/containers');
    state.dockerAvailable = Boolean(res.available);
    state.containers = res.containers || [];
    els.dockerContainerSelect.innerHTML = state.containers.length
      ? state.containers.map((c) => `<option value="${escapeHtml(c.name)}">${escapeHtml(c.name)} (${escapeHtml(c.image)})</option>`).join('')
      : `<option value="">${state.dockerAvailable ? 'No running containers' : 'Docker daemon is not running'}</option>`;
    if (state.preferences.dockerContainer) {
      els.dockerContainerSelect.value = state.preferences.dockerContainer;
    }
  }

  // ---------------------------------------------------------------------------
  // Snippets & History Slide-over Drawer
  // ---------------------------------------------------------------------------
  function renderLibraryDrawer() {
    const q = (els.librarySearchInput.value || '').trim().toLowerCase();

    if (state.librarySubTab === 'snippets') {
      const builtIn = window.BETTER_TINKER_RECIPES || [];
      const custom = (state.savedSnippets || []).map((s) => ({ ...s, isCustom: true }));
      const all = [...custom, ...builtIn].filter((s) =>
        !q || `${s.title} ${s.code}`.toLowerCase().includes(q)
      );

      els.libraryContent.innerHTML = all.map((s) => `
        <div class="lib-item">
          <div class="item-head">
            <strong>${escapeHtml(s.title)}</strong>
            <div style="display:flex;gap:6px;">
              <button class="btn-ghost-sm btn-open-snip" data-id="${escapeHtml(s.id)}" type="button">Open</button>
              ${s.isCustom ? `<button class="btn-ghost-sm btn-del-snip" data-id="${escapeHtml(s.id)}" type="button">Delete</button>` : ''}
            </div>
          </div>
          <pre class="code-preview">${escapeHtml(s.code)}</pre>
        </div>
      `).join('');

      els.libraryContent.querySelectorAll('.btn-open-snip').forEach((b) => {
        b.addEventListener('click', () => {
          const item = all.find((x) => x.id === b.dataset.id);
          if (item) {
            addTab(item.title, item.code);
            els.libraryDrawer.style.display = 'none';
            els.btnLibraryToggle.classList.remove('active');
          }
        });
      });

      els.libraryContent.querySelectorAll('.btn-del-snip').forEach((b) => {
        b.addEventListener('click', () => {
          state.savedSnippets = state.savedSnippets.filter((x) => x.id !== b.dataset.id);
          renderLibraryDrawer();
          scheduleSave();
        });
      });
      return;
    }

    const hist = (state.history || []).filter((h) => !q || `${h.targetLabel} ${h.code}`.toLowerCase().includes(q));
    if (!hist.length) {
      els.libraryContent.innerHTML = `<div class="empty-placeholder"><div class="empty-heading">No history yet</div></div>`;
      return;
    }

    els.libraryContent.innerHTML = hist.map((h, idx) => `
      <div class="lib-item">
        <div class="item-head">
          <span class="val-meta">${escapeHtml(h.targetLabel || '')} · ${h.exec_ms} ms</span>
          <button class="btn-ghost-sm btn-restore-hist" data-idx="${idx}" type="button">Load</button>
        </div>
        <pre class="code-preview">${escapeHtml(h.code)}</pre>
      </div>
    `).join('');

    els.libraryContent.querySelectorAll('.btn-restore-hist').forEach((b) => {
      b.addEventListener('click', () => {
        const item = hist[Number(b.dataset.idx || 0)];
        if (item) {
          setEditorValue(item.code, true);
          els.libraryDrawer.style.display = 'none';
          els.btnLibraryToggle.classList.remove('active');
          onEditorChanged();
        }
      });
    });
  }

  // ---------------------------------------------------------------------------
  // Visual Preferences & Event Listeners
  // ---------------------------------------------------------------------------
  function applyVisualPreferences() {
    const isDark = (state.preferences.theme || 'dark') === 'dark';
    document.documentElement.setAttribute('data-theme', isDark ? 'dark' : 'light');
    if (els.iconThemeSun && els.iconThemeMoon) {
      els.iconThemeSun.style.display = isDark ? 'block' : 'none';
      els.iconThemeMoon.style.display = isDark ? 'none' : 'block';
    }

    const fs = Math.max(12, Math.min(22, Number(state.preferences.fontSize || 15)));
    const lh = lineHeightPx();
    els.editorStage.style.setProperty('--editor-font-size', `${fs}px`);
    els.editorStage.style.setProperty('--editor-line-height', `${lh}px`);
    els.fontSizeLabel.textContent = `${fs}px`;

    if (monacoEditor && monacoApi) {
      monacoApi.editor.setTheme(isDark ? 'bt-dark' : 'bt-light');
      monacoEditor.updateOptions({ fontSize: fs, lineHeight: lh });
    }

    const isVert = state.preferences.splitDirection === 'vertical';
    els.workspaceSplit.classList.toggle('vertical', isVert);
    if (els.iconSplitHorizontal && els.iconSplitVertical) {
      els.iconSplitHorizontal.style.display = isVert ? 'none' : 'block';
      els.iconSplitVertical.style.display = isVert ? 'block' : 'none';
    }
    els.btnSplitToggle.title = isVert
      ? 'Layout: Stacked Top/Bottom (Click for Side-by-Side)'
      : 'Layout: Side-by-Side (Click to Stack Top/Bottom)';

    els.btnRollbackToggle.classList.toggle('active-amber', Boolean(state.preferences.rollbackTransaction));
    els.btnAutoRunToggle.classList.toggle('active-emerald', Boolean(state.preferences.autoRun));
    syncCanvasDimensions();
  }

  function onEditorChanged() {
    const tab = getActiveTab();
    if (tab) tab.code = getEditorValue();
    state.errorLine = null;
    updateCursorStatus();
    renderEditorOverlay();
    scheduleSave();

    if (state.preferences.autoRun) {
      clearTimeout(autoRunTimer);
      autoRunTimer = setTimeout(() => executeCode(true), 600);
    }
  }

  function bindEvents() {
    if (window.ResizeObserver && els.codeCanvas) {
      const ro = new ResizeObserver(() => {
        syncCanvasDimensions();
        syncEditorScroll();
      });
      ro.observe(els.codeCanvas);
    }

    // Global Cmd+K / Cmd+P for VS Code Command Palette
    window.addEventListener('keydown', (e) => {
      if ((e.metaKey || e.ctrlKey) && (e.key.toLowerCase() === 'k' || (e.shiftKey && e.key.toLowerCase() === 'p'))) {
        e.preventDefault();
        if (els.paletteModal.style.display !== 'none') closePalette();
        else openPalette();
      } else if (e.key === 'Escape' && els.paletteModal.style.display !== 'none') {
        e.preventDefault();
        closePalette();
      }
    });

    els.btnOpenPalette.addEventListener('click', openPalette);
    els.paletteModal.addEventListener('click', (e) => {
      if (e.target === els.paletteModal) closePalette();
    });
    els.paletteInput.addEventListener('input', filterPalette);
    els.paletteInput.addEventListener('keydown', (e) => {
      if (!state.paletteItems.length) return;
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        state.paletteIndex = (state.paletteIndex + 1) % state.paletteItems.length;
        renderPaletteList();
      } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        state.paletteIndex = (state.paletteIndex - 1 + state.paletteItems.length) % state.paletteItems.length;
        renderPaletteList();
      } else if (e.key === 'Enter') {
        e.preventDefault();
        const chosen = state.paletteItems[state.paletteIndex];
        closePalette();
        chosen?.run();
      }
    });

    els.codeInput.addEventListener('input', () => {
      onEditorChanged();
      ensureCaretVisible();
      triggerAutocomplete(false);
    });

    if (els.codeCanvas) {
      els.codeCanvas.addEventListener('scroll', syncEditorScroll);
    }

    els.codeInput.addEventListener('click', () => {
      updateCursorStatus();
      closeAutocomplete();
    });

    els.codeInput.addEventListener('keyup', (e) => {
      if (!['ArrowDown', 'ArrowUp', 'Enter', 'Tab', 'Escape'].includes(e.key) || els.acPopup.style.display === 'none') {
        updateCursorStatus();
        if (['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End'].includes(e.key)) {
          ensureCaretVisible();
        }
      }
    });

    els.codeInput.addEventListener('keydown', (e) => {
      if ((e.metaKey || e.ctrlKey) && e.key === 'Enter') {
        e.preventDefault();
        closeAutocomplete();
        executeCode(false);
        return;
      }

      const isMacSuggestKey =
        (e.metaKey && !e.shiftKey && !e.altKey && e.key.toLowerCase() === 'i') ||
        (e.altKey && !e.metaKey && !e.ctrlKey && (e.code === 'Space' || e.key === 'Escape')) ||
        (e.ctrlKey && e.code === 'Space');

      if (isMacSuggestKey) {
        e.preventDefault();
        triggerAutocomplete(true);
        return;
      }

      if (els.acPopup.style.display !== 'none' && state.acItems.length > 0) {
        if (e.key === 'ArrowDown') {
          e.preventDefault();
          state.acIndex = (state.acIndex + 1) % state.acItems.length;
          renderAutocompletePopup();
          return;
        }
        if (e.key === 'ArrowUp') {
          e.preventDefault();
          state.acIndex = (state.acIndex - 1 + state.acItems.length) % state.acItems.length;
          renderAutocompletePopup();
          return;
        }
        if (e.key === 'Tab' || e.key === 'Enter') {
          e.preventDefault();
          acceptAutocomplete();
          return;
        }
        if (e.key === 'Escape') {
          e.preventDefault();
          closeAutocomplete();
          return;
        }
      }

      if ((e.metaKey || e.ctrlKey) && e.key === '/') {
        e.preventDefault();
        toggleComment();
        return;
      }

      if (e.key === 'Tab') {
        e.preventDefault();
        indentSelection(e.shiftKey);
        return;
      }

      if (e.key === 'Enter') {
        const s = els.codeInput.selectionStart;
        const end = els.codeInput.selectionEnd;
        if (s === end) {
          const line = els.codeInput.value.slice(0, s).split('\n').pop() || '';
          let indent = (line.match(/^(\s*)/) || ['', ''])[1];
          if (/[{(\[:]\s*$/.test(line)) indent += '    ';
          e.preventDefault();
          const v = els.codeInput.value;
          els.codeInput.value = v.slice(0, s) + '\n' + indent + v.slice(end);
          els.codeInput.setSelectionRange(s + 1 + indent.length, s + 1 + indent.length);
          onEditorChanged();
          ensureCaretVisible();
          return;
        }
      }

      const pairs = { '(': ')', '[': ']', '{': '}', "'": "'", '"': '"' };
      if (pairs[e.key] && !e.metaKey && !e.ctrlKey && !e.altKey) {
        const s = els.codeInput.selectionStart;
        const end = els.codeInput.selectionEnd;
        const nextCh = els.codeInput.value[s] || '';

        // Skip over existing closing delimiter when typing closing quote/paren
        if ((e.key === "'" || e.key === '"') && nextCh === e.key && s === end) {
          e.preventDefault();
          els.codeInput.setSelectionRange(s + 1, s + 1);
          closeAutocomplete();
          updateCursorStatus();
          return;
        }

        if (s === end && !/[a-zA-Z0-9_$]/.test(nextCh)) {
          e.preventDefault();
          const v = els.codeInput.value;
          els.codeInput.value = v.slice(0, s) + e.key + pairs[e.key] + v.slice(end);
          els.codeInput.setSelectionRange(s + 1, s + 1);
          onEditorChanged();
          ensureCaretVisible();
          if (e.key === "'" || e.key === '"') {
            triggerAutocomplete(false);
          }
        }
      }
    });

    els.btnRun.addEventListener('click', () => executeCode(false));
    els.btnAddTab.addEventListener('click', () => addTab());

    els.btnInsertMagic.addEventListener('click', () => {
      if (monacoEditor && monacoApi) {
        const model = monacoEditor.getModel();
        const pos = monacoEditor.getPosition();
        if (model && pos) {
          const lineTxt = model.getLineContent(pos.lineNumber) || '';
          if (!/\/\/\s*\?/.test(lineTxt) && lineTxt.trim() !== '' && !lineTxt.trim().startsWith('<?')) {
            const suffix = lineTxt.trim().endsWith(';') ? ' //?' : '; //?';
            const colEnd = lineTxt.length + 1;
            monacoEditor.executeEdits('better-tinker', [{
              range: new monacoApi.Range(pos.lineNumber, colEnd, pos.lineNumber, colEnd),
              text: suffix,
              forceMoveMarkers: true
            }]);
          }
        }
        monacoEditor.focus();
        return;
      }
      const pos = els.codeInput.selectionStart || 0;
      const val = els.codeInput.value;
      const lineEnd = val.indexOf('\n', pos);
      const insertAt = lineEnd === -1 ? val.length : lineEnd;
      const lineStart = val.lastIndexOf('\n', pos - 1) + 1;
      const lineTxt = val.slice(lineStart, insertAt);
      if (!/\/\/\s*\?/.test(lineTxt) && lineTxt.trim() !== '' && !lineTxt.trim().startsWith('<?')) {
        const suffix = lineTxt.trim().endsWith(';') ? ' //?' : '; //?';
        els.codeInput.value = val.slice(0, insertAt) + suffix + val.slice(insertAt);
        onEditorChanged();
      }
      els.codeInput.focus({ preventScroll: true });
    });

    els.btnRollbackToggle.addEventListener('click', () => {
      state.preferences.rollbackTransaction = !state.preferences.rollbackTransaction;
      applyVisualPreferences();
      scheduleSave();
    });

    els.btnAutoRunToggle.addEventListener('click', () => {
      state.preferences.autoRun = !state.preferences.autoRun;
      applyVisualPreferences();
      scheduleSave();
    });

    els.btnSplitToggle.addEventListener('click', () => {
      state.preferences.splitDirection = state.preferences.splitDirection === 'vertical' ? 'horizontal' : 'vertical';
      els.editorPane.style.width = '';
      els.editorPane.style.height = '';
      applyVisualPreferences();
      scheduleSave();
    });

    els.btnToggleTheme.addEventListener('click', () => {
      state.preferences.theme = state.preferences.theme === 'dark' ? 'light' : 'dark';
      applyVisualPreferences();
      scheduleSave();
    });

    els.btnFontUp.addEventListener('click', () => {
      state.preferences.fontSize = Math.min(22, Number(state.preferences.fontSize || 15) + 1);
      applyVisualPreferences();
      renderEditorOverlay();
      scheduleSave();
    });

    els.btnFontDown.addEventListener('click', () => {
      state.preferences.fontSize = Math.max(12, Number(state.preferences.fontSize || 15) - 1);
      applyVisualPreferences();
      renderEditorOverlay();
      scheduleSave();
    });

    // Drawer
    els.btnLibraryToggle.addEventListener('click', () => {
      const open = els.libraryDrawer.style.display === 'none';
      els.libraryDrawer.style.display = open ? 'flex' : 'none';
      els.btnLibraryToggle.classList.toggle('active', open);
      if (open) renderLibraryDrawer();
    });
    els.btnCloseDrawer.addEventListener('click', () => {
      els.libraryDrawer.style.display = 'none';
      els.btnLibraryToggle.classList.remove('active');
    });
    els.btnLibSnippets.addEventListener('click', () => {
      state.librarySubTab = 'snippets';
      els.btnLibSnippets.classList.add('active');
      els.btnLibHistory.classList.remove('active');
      renderLibraryDrawer();
    });
    els.btnLibHistory.addEventListener('click', () => {
      state.librarySubTab = 'history';
      els.btnLibHistory.classList.add('active');
      els.btnLibSnippets.classList.remove('active');
      renderLibraryDrawer();
    });
    els.librarySearchInput.addEventListener('input', renderLibraryDrawer);

    // Environment Modal
    els.btnOpenEnvModal.addEventListener('click', openEnvModal);
    els.btnCloseEnvModal.addEventListener('click', () => (els.envModal.style.display = 'none'));
    els.envModal.addEventListener('click', (e) => {
      if (e.target === els.envModal) els.envModal.style.display = 'none';
    });

    els.segModePlayground.addEventListener('click', async () => {
      setEnvModalMode('playground');
      state.preferences.driver = 'local';
      state.preferences.projectPath = '';
      els.envModal.style.display = 'none';
      scheduleSave();
      await refreshIntrospection();
    });
    els.segModeLocal.addEventListener('click', async () => {
      setEnvModalMode('local');
      await browseToPath(state.preferences.projectPath || '');
    });
    els.segModeDocker.addEventListener('click', async () => {
      setEnvModalMode('docker');
      await refreshContainersList();
    });

    els.phpBinarySelect.addEventListener('change', () => {
      state.preferences.phpBinary = els.phpBinarySelect.value;
      updateEnvPill();
      scheduleSave();
    });

    let pathInputTimer = null;
    els.manualPathInput.addEventListener('input', () => {
      clearTimeout(pathInputTimer);
      const typed = els.manualPathInput.value.trim();
      if (typed.startsWith('/')) {
        pathInputTimer = setTimeout(() => browseToPath(typed, false), 260);
      }
    });
    els.manualPathInput.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') {
        e.preventDefault();
        const typed = els.manualPathInput.value.trim();
        if (typed) browseToPath(typed, true);
      }
    });
    els.btnGoPath.addEventListener('click', () => browseToPath(els.manualPathInput.value.trim(), true));
    els.btnParentDir.addEventListener('click', () => {
      if (state.browserParentPath) browseToPath(state.browserParentPath, true);
    });
    els.btnSelectCurrentDir.addEventListener('click', () => {
      const target = els.manualPathInput.value.trim() || state.browserCurrentPath;
      applyLocalProject(target);
    });

    els.btnRefreshContainers.addEventListener('click', refreshContainersList);
    els.dockerContainerSelect.addEventListener('change', () => {
      const found = state.containers.find((c) => c.name === els.dockerContainerSelect.value);
      if (found?.workdir) els.dockerWorkdirInput.value = found.workdir;
    });
    els.btnApplyDocker.addEventListener('click', async () => {
      state.preferences.driver = 'docker';
      state.preferences.dockerContainer = els.dockerContainerSelect.value;
      state.preferences.dockerWorkdir = els.dockerWorkdirInput.value.trim() || '/var/www/html';
      els.envModal.style.display = 'none';
      scheduleSave();
      await refreshIntrospection(true);
    });

    // Save Snippet
    els.btnSaveSnippet.addEventListener('click', () => {
      els.snippetTitleInput.value = '';
      els.snippetModal.style.display = 'flex';
      els.snippetTitleInput.focus();
    });
    els.btnCloseSnippetModal.addEventListener('click', () => (els.snippetModal.style.display = 'none'));
    els.btnConfirmSaveSnippet.addEventListener('click', () => {
      const title = els.snippetTitleInput.value.trim() || `Snippet ${state.savedSnippets.length + 1}`;
      state.savedSnippets.unshift({ id: 'snip-' + Date.now(), title, code: getEditorValue() });
      els.snippetModal.style.display = 'none';
      if (state.librarySubTab === 'snippets' && els.libraryDrawer.style.display !== 'none') {
        renderLibraryDrawer();
      }
      scheduleSave();
      showToast('Snippet saved');
    });

    els.btnClearOutput.addEventListener('click', clearOutput);

    els.btnCopyResult.addEventListener('click', () => {
      if (!state.lastResult) return;
      navigator.clipboard?.writeText(JSON.stringify(state.lastResult, null, 2));
      showToast('Copied JSON output');
    });

    // Output Tabs
    document.querySelectorAll('.out-tab').forEach((btn) => {
      btn.addEventListener('click', () => {
        const panel = btn.dataset.panel;
        document.querySelectorAll('.out-tab').forEach((b) => b.classList.toggle('active', b === btn));
        document.querySelectorAll('.insp-panel').forEach((p) => p.classList.toggle('active', p.id === `panel-${panel}`));
      });
    });

    els.modelSearchInput.addEventListener('input', renderModelsPanel);

    // Split Resizer
    let dragging = false;
    els.splitDivider.addEventListener('mousedown', () => {
      dragging = true;
      els.splitDivider.classList.add('dragging');
      document.body.style.userSelect = 'none';
    });
    window.addEventListener('mousemove', (e) => {
      if (!dragging) return;
      const rect = els.workspaceSplit.getBoundingClientRect();
      if (state.preferences.splitDirection === 'vertical') {
        const pct = Math.max(20, Math.min(80, ((e.clientY - rect.top) / rect.height) * 100));
        els.editorPane.style.height = `${pct}%`;
      } else {
        const pct = Math.max(25, Math.min(75, ((e.clientX - rect.left) / rect.width) * 100));
        els.editorPane.style.width = `${pct}%`;
      }
      syncCanvasDimensions();
    });
    window.addEventListener('mouseup', () => {
      if (dragging) {
        dragging = false;
        els.splitDivider.classList.remove('dragging');
        document.body.style.userSelect = '';
        syncCanvasDimensions();
      }
    });
  }

  function indentSelection(isShift) {
    const v = els.codeInput.value;
    const s = els.codeInput.selectionStart;
    const e = els.codeInput.selectionEnd;
    if (s === e && !isShift) {
      els.codeInput.value = v.slice(0, s) + '    ' + v.slice(e);
      els.codeInput.setSelectionRange(s + 4, s + 4);
      onEditorChanged();
      ensureCaretVisible();
      return;
    }
    const lineStart = v.lastIndexOf('\n', s - 1) + 1;
    const updated = v.slice(lineStart, e).split('\n')
      .map((l) => (isShift ? l.replace(/^ {1,4}|\t/, '') : '    ' + l))
      .join('\n');
    els.codeInput.value = v.slice(0, lineStart) + updated + v.slice(e);
    els.codeInput.setSelectionRange(lineStart, lineStart + updated.length);
    onEditorChanged();
    ensureCaretVisible();
  }

  function toggleComment() {
    const v = els.codeInput.value;
    const s = els.codeInput.selectionStart;
    const e = els.codeInput.selectionEnd;
    const lineStart = v.lastIndexOf('\n', s - 1) + 1;
    const nl = v.indexOf('\n', e);
    const lineEnd = nl === -1 ? v.length : nl;
    const lines = v.slice(lineStart, lineEnd).split('\n');
    const allCmt = lines.every((l) => !l.trim() || l.trim().startsWith('//'));
    const updated = lines.map((l) => (!l.trim() ? l : (allCmt ? l.replace(/^(\s*)\/\/\s?/, '$1') : l.replace(/^(\s*)/, '$1// ')))).join('\n');
    els.codeInput.value = v.slice(0, lineStart) + updated + v.slice(lineEnd);
    els.codeInput.setSelectionRange(lineStart, lineStart + updated.length);
    onEditorChanged();
  }

  async function init() {
    await initMonacoEditor();
    bindEvents();
    const res = await api('/api/status');

    state.phpBinaries = res.php_binaries || [];
    state.phpSymbols = res.php_symbols || { functions: [], classes: [], constants: [] };
    state.dockerAvailable = Boolean(res.docker?.available);
    state.containers = res.docker?.containers || [];

    const st = res.state || {};
    state.tabs = Array.isArray(st.tabs) && st.tabs.length ? st.tabs : [{ id: 'tab-1', title: 'Scratch 1', code: "<?php\n\n" }];
    state.activeTabId = st.activeTabId || state.tabs[0].id;
    state.savedSnippets = st.savedSnippets || [];
    state.recentProjects = st.recentProjects || [];
    state.history = st.history || [];
    state.preferences = { ...state.preferences, ...(st.preferences || {}) };
    if (!state.preferences.fontSize || state.preferences.fontSize < 14) {
      state.preferences.fontSize = 15;
    }

    els.phpBinarySelect.innerHTML = state.phpBinaries.map((b) =>
      `<option value="${escapeHtml(b.path)}">PHP ${escapeHtml(b.version)} (${escapeHtml(b.path)})</option>`
    ).join('');
    if (state.preferences.phpBinary) els.phpBinarySelect.value = state.preferences.phpBinary;
    else if (state.phpBinaries[0]) state.preferences.phpBinary = state.phpBinaries[0].path;

    els.dockerWorkdirInput.value = state.preferences.dockerWorkdir || '/var/www/html';

    applyVisualPreferences();
    renderTabs();

    const active = getActiveTab();
    setEditorValue(active ? active.code : "<?php\n\n", true);
    renderEditorOverlay();
    await refreshIntrospection();
  }

  init();
})();
