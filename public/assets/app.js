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
    rev: 0,
    loaded: false,
    defaultsSeeded: false,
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
  let saveRetryTimer = null;
  let saveInFlight = null;
  let saveQueued = false;
  let saveFailures = 0;
  let editSeq = 0;
  let dirty = false;
  // Last successfully persisted snapshot, used to send only real changes.
  const savedBaseline = { tabs: {}, preferences: {}, snippets: {} };
  let autoRunTimer = null;
  let acTriggerTimer = null;
  let overlayFrame = null;
  let activeRunId = null;
  let activeAbortController = null;
  let pendingAutoRun = false;
  let introspectSeq = 0;
  const tabOutputs = new Map();

  const $ = (id) => document.getElementById(id);

  // Collapse bursts of events (typing in a search box, keystrokes) into one call.
  function debounce(fn, wait = 120) {
    let timer = null;
    return (...args) => {
      clearTimeout(timer);
      timer = setTimeout(() => {
        timer = null;
        fn(...args);
      }, wait);
    };
  }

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
    btnOpenAboutModal: $('btnOpenAboutModal'),
    btnOpenEnvModal: $('btnOpenEnvModal'),
    envDot: $('envDot'),
    envLabel: $('envLabel'),
    btnRefreshIntrospection: $('btnRefreshIntrospection'),
    btnOpenPalette: $('btnOpenPalette'),
    paletteModal: $('paletteModal'),
    paletteInput: $('paletteInput'),
    paletteList: $('paletteList'),
    paletteCount: $('paletteCount'),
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
    outputFilterBar: $('outputFilterBar'),
    outputSearchInput: $('outputSearchInput'),
    queriesFilterBar: $('queriesFilterBar'),
    querySearchInput: $('querySearchInput'),
    modelsContent: $('modelsContent'),
    modelFilterBar: $('modelFilterBar'),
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
    sectionPlayground: $('sectionPlayground'),
    btnApplyPlayground: $('btnApplyPlayground'),
    sectionLocalFolder: $('sectionLocalFolder'),
    sectionDocker: $('sectionDocker'),
    phpBinarySelect: $('phpBinarySelect'),
    phpBinaryTrigger: $('phpBinaryTrigger'),
    phpBinaryTriggerText: $('phpBinaryTriggerText'),
    phpBinaryMenu: $('phpBinaryMenu'),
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
    dockerContainerTrigger: $('dockerContainerTrigger'),
    dockerContainerTriggerText: $('dockerContainerTriggerText'),
    dockerContainerMenu: $('dockerContainerMenu'),
    dockerWorkdirInput: $('dockerWorkdirInput'),
    btnRefreshContainers: $('btnRefreshContainers'),
    btnApplyDocker: $('btnApplyDocker'),
    snippetModal: $('snippetModal'),
    btnCloseSnippetModal: $('btnCloseSnippetModal'),
    snippetTitleInput: $('snippetTitleInput'),
    btnConfirmSaveSnippet: $('btnConfirmSaveSnippet'),
    aboutModal: $('aboutModal'),
    btnCloseAboutModal: $('btnCloseAboutModal'),
    btnAboutDone: $('btnAboutDone'),
    aboutVersion: $('aboutVersion'),
    aboutPhpVersion: $('aboutPhpVersion'),
    aboutRuntimeMode: $('aboutRuntimeMode'),
    toast: $('toast')
  };

  const output = window.BetterTinkerOutput.createRenderer({ els, escapeHtml, shortClass, jumpToEditorLine, showToast });

  const customSelects = [];
  let customSelectGlobalListenersBound = false;

  function closeOpenCustomSelects(restoreFocus = false, except = null) {
    let closedAny = false;
    for (const instance of customSelects) {
      if (instance === except) continue;
      if (instance.isOpen()) {
        instance.close(restoreFocus);
        closedAny = true;
      }
    }
    return closedAny;
  }

  function bindCustomSelectGlobalListeners() {
    if (customSelectGlobalListenersBound) return;
    customSelectGlobalListenersBound = true;

    document.addEventListener('pointerdown', (e) => {
      const target = e.target instanceof Element ? e.target : null;
      if (!target) {
        closeOpenCustomSelects(false);
        return;
      }
      for (const instance of customSelects) {
        if (!instance.isOpen()) continue;
        if (!instance.containsTarget(target)) {
          instance.close(false);
        }
      }
    });

    window.addEventListener('resize', () => closeOpenCustomSelects(false));
    const modalBody = els.envModal ? els.envModal.querySelector('.modal-body') : null;
    if (modalBody) {
      modalBody.addEventListener('scroll', () => closeOpenCustomSelects(false), { passive: true });
    }
  }

  /**
   * Accessible Islands listbox backed by a canonical native <select> element.
   */
  function createCustomSelect({ selectEl, triggerEl, textEl, menuEl, placeholder = 'Select option' }) {
    if (!selectEl || !triggerEl || !textEl || !menuEl) {
      return { sync() {}, open() {}, close() {}, isOpen: () => false, containsTarget: () => false };
    }

    bindCustomSelectGlobalListeners();

    const checkSvg = '<svg class="field-select-option-check" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"></polyline></svg>';
    let activeIndex = -1;
    let optionButtons = [];

    const isOpen = () => !menuEl.hidden;

    const highlightIndex = (idx) => {
      if (!optionButtons.length) {
        activeIndex = -1;
        return;
      }
      const clamped = ((idx % optionButtons.length) + optionButtons.length) % optionButtons.length;
      activeIndex = clamped;
      optionButtons.forEach((btn, i) => {
        btn.classList.toggle('is-active', i === clamped);
      });
      optionButtons[clamped].scrollIntoView({ block: 'nearest' });
    };

    const sync = () => {
      const options = Array.from(selectEl.options);
      const selectedIdx = selectEl.selectedIndex >= 0 ? selectEl.selectedIndex : (options.length ? 0 : -1);
      const selectedOpt = selectedIdx >= 0 ? options[selectedIdx] : null;
      const label = selectedOpt ? selectedOpt.textContent : placeholder;
      textEl.textContent = label;
      triggerEl.title = label;

      menuEl.innerHTML = options.map((opt, idx) => {
        const selected = idx === selectedIdx;
        const text = opt.textContent || '';
        return `
          <button class="field-select-option${selected ? ' is-selected' : ''}" type="button" role="option" aria-selected="${selected ? 'true' : 'false'}" data-value="${escapeHtml(opt.value)}" data-index="${idx}" title="${escapeHtml(text)}">
            <span class="field-select-option-label">${escapeHtml(text)}</span>
            ${checkSvg}
          </button>
        `;
      }).join('');

      optionButtons = Array.from(menuEl.querySelectorAll('.field-select-option'));
      optionButtons.forEach((btn, idx) => {
        btn.addEventListener('click', (e) => {
          e.stopPropagation();
          selectIndex(idx);
        });
      });
    };

    const positionMenu = () => {
      const rect = triggerEl.getBoundingClientRect();
      const viewportH = window.innerHeight || document.documentElement.clientHeight;
      const spaceBelow = viewportH - rect.bottom - 12;
      const spaceAbove = rect.top - 12;
      const width = Math.max(180, Math.round(rect.width));

      menuEl.style.width = `${width}px`;
      menuEl.style.left = `${Math.max(8, Math.round(rect.left))}px`;

      const flipAbove = spaceBelow < 160 && spaceAbove > spaceBelow;
      const maxH = Math.max(80, Math.min(240, flipAbove ? spaceAbove : spaceBelow));
      menuEl.style.maxHeight = `${Math.round(maxH)}px`;

      if (flipAbove) {
        const actualH = Math.min(menuEl.scrollHeight || maxH, maxH);
        menuEl.style.top = `${Math.max(8, Math.round(rect.top - actualH - 6))}px`;
      } else {
        menuEl.style.top = `${Math.round(rect.bottom + 6)}px`;
      }
    };

    const close = (restoreFocus = false) => {
      if (!isOpen()) return;
      menuEl.hidden = true;
      triggerEl.setAttribute('aria-expanded', 'false');
      activeIndex = -1;
      optionButtons.forEach((btn) => btn.classList.remove('is-active'));
      if (restoreFocus) triggerEl.focus();
    };

    const open = () => {
      sync();
      closeOpenCustomSelects(false, instance);
      if (!optionButtons.length) return;
      menuEl.hidden = false;
      triggerEl.setAttribute('aria-expanded', 'true');
      positionMenu();
      const selectedIdx = Math.max(0, selectEl.selectedIndex);
      highlightIndex(selectedIdx);
    };

    const selectIndex = (idx) => {
      if (idx < 0 || idx >= selectEl.options.length) return;
      const changed = selectEl.selectedIndex !== idx;
      selectEl.selectedIndex = idx;
      sync();
      close(true);
      if (changed) {
        selectEl.dispatchEvent(new Event('change'));
      }
    };

    triggerEl.addEventListener('click', (e) => {
      e.stopPropagation();
      if (isOpen()) {
        close(false);
      } else {
        open();
      }
    });

    triggerEl.addEventListener('keydown', (e) => {
      if (e.key === 'Tab') {
        close(false);
        return;
      }
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        if (!isOpen()) {
          open();
        } else {
          highlightIndex(activeIndex + 1);
        }
        return;
      }
      if (e.key === 'ArrowUp') {
        e.preventDefault();
        if (!isOpen()) {
          open();
        } else {
          highlightIndex(activeIndex - 1);
        }
        return;
      }
      if (e.key === 'Home' && isOpen()) {
        e.preventDefault();
        highlightIndex(0);
        return;
      }
      if (e.key === 'End' && isOpen()) {
        e.preventDefault();
        highlightIndex(optionButtons.length - 1);
        return;
      }
      if (e.key === 'Enter' || e.key === ' ') {
        e.preventDefault();
        if (isOpen()) {
          if (activeIndex >= 0) selectIndex(activeIndex);
        } else {
          open();
        }
      }
    });

    const containsTarget = (node) => triggerEl.contains(node) || menuEl.contains(node);
    const instance = { sync, open, close, isOpen, containsTarget };
    customSelects.push(instance);
    sync();
    return instance;
  }

  const phpBinarySelectUI = createCustomSelect({
    selectEl: els.phpBinarySelect,
    triggerEl: els.phpBinaryTrigger,
    textEl: els.phpBinaryTriggerText,
    menuEl: els.phpBinaryMenu,
    placeholder: 'System PHP (default)'
  });

  const dockerContainerSelectUI = createCustomSelect({
    selectEl: els.dockerContainerSelect,
    triggerEl: els.dockerContainerTrigger,
    textEl: els.dockerContainerTriggerText,
    menuEl: els.dockerContainerMenu,
    placeholder: 'Select a container'
  });

  async function api(path, method = 'GET', body = null, signal = null, keepalive = false) {
    const opts = {
      method,
      signal,
      headers: {
        Accept: 'application/json',
        'X-Better-Tinker': '1'
      }
    };
    if (body !== null) {
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(body);
      // Browsers reject keepalive bodies larger than 64 KiB.
      if (keepalive && new Blob([opts.body]).size < 60000) opts.keepalive = true;
    } else if (keepalive) {
      opts.keepalive = true;
    }
    const res = await fetch(path, opts);
    const text = await res.text();
    if (!text) {
      return { ok: res.ok };
    }
    try {
      return JSON.parse(text);
    } catch {
      return { ok: false, error: `Invalid response from ${path} (HTTP ${res.status})` };
    }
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
        case 'collection': return val.count != null ? `Collection(${val.count})` : 'Collection(…)';
        case 'datetime': return val.formatted || val.iso;
        case 'enum': return `${shortClass(val.class)}::${val.name}`;
        case 'special_float': return String(val.value);
        case 'binary': return `binary(${val.length ?? 0}B)`;
        case 'resource': return `resource(${val.resource_type || 'unknown'})`;
        case 'circular_ref': return `*circular ${shortClass(val.class)}*`;
        case 'array_summary': return `array(${val.count ?? 0})`;
        case 'object_summary': return `${shortClass(val.class)}#${val.object_id ?? '?'} {…}`;
        case 'uninitialized': return 'uninitialized';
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
        const { registerBetterPhpLanguage, registerThemes, registerHoverProvider } = window.BetterTinkerMonaco;
        registerBetterPhpLanguage(monaco);
        registerThemes(monaco);
        registerHoverProvider(monaco, () => state);

        const isDark = (state.preferences.theme || 'dark') === 'dark';
        const fs = Math.max(12, Math.min(22, Number(state.preferences.fontSize || 15)));

        monacoEditor = monaco.editor.create(els.monacoContainer, {
          value: '',
          language: 'bt-php',
          theme: isDark ? 'bt-dark' : 'bt-light',
          automaticLayout: true,
          fontFamily: '"JetBrains Mono", "Vazirmatn", ui-monospace, "SF Mono", Menlo, Monaco, Consolas, monospace',
          fontWeight: '500',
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

        monacoEditor.addCommand(monaco.KeyMod.CtrlCmd | monaco.KeyMod.Shift | monaco.KeyCode.Enter, executeSelectedCode);

        // Open Command Palette: Cmd+K / Ctrl+K (override Monaco's chord prefix)
        monacoEditor.addCommand(monaco.KeyMod.CtrlCmd | monaco.KeyCode.KeyK, () => {
          closeAutocomplete();
          openPalette();
        });

        // Trigger IntelliSense: Cmd+I, Alt+Space, Ctrl+Space
        monacoEditor.addCommand(monaco.KeyMod.CtrlCmd | monaco.KeyCode.KeyI, () => triggerAutocomplete(true));
        monacoEditor.addCommand(monaco.KeyMod.Alt | monaco.KeyCode.Space, () => triggerAutocomplete(true));
        monacoEditor.addCommand(monaco.KeyMod.WinCtrl | monaco.KeyCode.Space, () => triggerAutocomplete(true));
        monacoEditor.addCommand(monaco.KeyMod.CtrlCmd | monaco.KeyCode.Space, () => triggerAutocomplete(true));

        // Intercept navigation keys when Better Tinker's autocomplete popup is visible
        monacoEditor.onKeyDown((e) => {
          if (acOpen()) {
            if (e.keyCode === monaco.KeyCode.DownArrow) {
              e.preventDefault();
              e.stopPropagation();
              const prevIndex = state.acIndex;
              state.acIndex = (state.acIndex + 1) % state.acItems.length;
              updateAutocompleteSelection(prevIndex);
              return;
            }
            if (e.keyCode === monaco.KeyCode.UpArrow) {
              e.preventDefault();
              e.stopPropagation();
              const prevIndex = state.acIndex;
              state.acIndex = (state.acIndex - 1 + state.acItems.length) % state.acItems.length;
              updateAutocompleteSelection(prevIndex);
              return;
            }
            if ((e.keyCode === monaco.KeyCode.Enter && !e.ctrlKey && !e.metaKey) || e.keyCode === monaco.KeyCode.Tab) {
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
          scheduleAutocomplete();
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

  // Keystrokes only need one overlay render per frame; explicit updates
  // (after a run, magic values, errors) still call renderEditorOverlay().
  function scheduleOverlayRender() {
    if (overlayFrame !== null) return;
    overlayFrame = requestAnimationFrame(() => {
      overlayFrame = null;
      renderEditorOverlay();
    });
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
      { title: 'Run Code', sub: 'Execution', keys: ['⌘', 'Enter'], run: () => executeCode(false) },
      { title: 'Run Selected Code', sub: 'Execution', keys: ['⌘', '⇧', 'Enter'], run: executeSelectedCode },
      { title: 'Switch Execution Environment (Local / Docker)', sub: 'Environment', run: () => openEnvModal() },
      { title: 'New Scratchpad Tab', sub: 'Tabs', run: () => addTab() },
      { title: 'Duplicate Active Tab', sub: 'Tabs', run: () => addTab(`${getActiveTab().title} (Copy)`, getEditorValue()) },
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
      { title: 'Refresh Project Models & IntelliSense', sub: 'Laravel', run: () => introspectTarget(true, true) },
      { title: 'Clear Output Panel', sub: 'Output', run: () => clearOutput() },
      { title: 'About Better Tinker', sub: 'Info', run: () => openAboutModal() }
    ];

    for (const r of (window.BETTER_TINKER_RECIPES || [])) {
      cmds.push({
        title: r.title,
        sub: r.category || 'Snippet',
        isRecipe: true,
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

  function closePalette(restoreFocus = true) {
    els.paletteModal.style.display = 'none';
    if (restoreFocus) {
      focusEditor();
    }
  }

  function filterPalette() {
    const q = els.paletteInput.value.trim().toLowerCase();
    state.paletteItems = buildPaletteCommands().filter((c) => {
      if (!q) return true;
      const haystack = `${c.isRecipe ? 'recipe ' : ''}${c.title} ${c.sub}`.toLowerCase();
      return haystack.includes(q);
    });
    state.paletteIndex = 0;
    renderPaletteList();
  }

  function updatePaletteSelection(scrollIntoView = false) {
    const items = els.paletteList.querySelectorAll('.palette-item');
    items.forEach((node, idx) => {
      node.classList.toggle('selected', idx === state.paletteIndex);
    });
    if (scrollIntoView) {
      items[state.paletteIndex]?.scrollIntoView({ block: 'nearest' });
    }
  }

  function renderPaletteList() {
    if (els.paletteCount) {
      const n = state.paletteItems.length;
      els.paletteCount.textContent = `${n} ${n === 1 ? 'item' : 'items'}`;
    }

    if (!state.paletteItems.length) {
      els.paletteList.innerHTML = `<div style="padding:18px 14px;text-align:center;color:var(--fg-muted);">No matching commands</div>`;
      return;
    }

    els.paletteList.innerHTML = state.paletteItems.map((item, idx) => {
      const meta = item.keys
        ? `<span class="palette-item-keys">${item.keys.map((k) => `<kbd class="mini-kbd">${escapeHtml(k)}</kbd>`).join('')}</span>`
        : `<span class="palette-item-tag${item.isRecipe ? ' recipe' : ''}">${escapeHtml(item.isRecipe ? `Recipe · ${item.sub}` : item.sub)}</span>`;
      return `
        <div class="palette-item${idx === state.paletteIndex ? ' selected' : ''}" data-idx="${idx}">
          <span class="palette-item-title">${escapeHtml(item.title)}</span>
          <span class="palette-item-meta">${meta}</span>
        </div>
      `;
    }).join('');

    els.paletteList.querySelector('.palette-item.selected')?.scrollIntoView({ block: 'nearest' });

    els.paletteList.querySelectorAll('.palette-item').forEach((el) => {
      el.addEventListener('mouseenter', () => {
        const idx = Number(el.dataset.idx || 0);
        if (idx === state.paletteIndex) return;
        state.paletteIndex = idx;
        updatePaletteSelection(false);
      });
      el.addEventListener('click', () => {
        const item = state.paletteItems[Number(el.dataset.idx || 0)];
        closePalette(false);
        item?.run();
      });
    });
  }

  // ---------------------------------------------------------------------------
  // Smart Context-Aware PHP & Laravel IntelliSense
  // ---------------------------------------------------------------------------
  // Auto-triggered completions (as opposed to Cmd+I) can wait a beat: typing
  // "use" should compute once, not on every intermediate prefix.
  function scheduleAutocomplete(delay = 60) {
    clearTimeout(acTriggerTimer);
    acTriggerTimer = setTimeout(() => {
      acTriggerTimer = null;
      triggerAutocomplete(false);
    }, delay);
  }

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
    const viewW = window.innerWidth || document.documentElement.clientWidth || 1024;
    const viewH = window.innerHeight || document.documentElement.clientHeight || 768;
    let caretTop = 80;
    let caretBottom = 104;
    let rawLeft = 24;
    let popupWidth = 420;

    if (monacoEditor && els.editorStage) {
      const model = monacoEditor.getModel();
      const stageRect = els.editorStage.getBoundingClientRect();
      const monacoRect = els.monacoContainer.getBoundingClientRect();
      popupWidth = Math.min(420, Math.max(240, Math.floor(Math.min(stageRect.width, viewW) - 16)));
      const startPos = model ? model.getPositionAt(result.replaceRange[0]) : monacoEditor.getPosition();
      const vis = startPos ? monacoEditor.getScrolledVisiblePosition(startPos) : null;
      if (vis) {
        caretTop = monacoRect.top + vis.top;
        caretBottom = caretTop + vis.height;
        rawLeft = monacoRect.left + vis.left;
      } else {
        caretTop = stageRect.top + 24;
        caretBottom = caretTop + 20;
        rawLeft = stageRect.left + 24;
      }
    } else if (els.codeCanvas) {
      const canvasRect = els.codeCanvas.getBoundingClientRect();
      const before = fullCode.slice(0, result.replaceRange[0]);
      const lines = before.split('\n');
      const lineIdx = lines.length - 1;
      const colLen = (lines[lineIdx] || '').replace(/\t/g, '    ').length;
      const lh = lineHeightPx();
      const cw = charWidthPx();
      const sTop = els.codeCanvas.scrollTop;
      const sLeft = els.codeCanvas.scrollLeft;

      popupWidth = Math.min(420, Math.max(240, Math.floor(Math.min(canvasRect.width, viewW) - 16)));
      caretTop = canvasRect.top + 16 + lineIdx * lh - sTop;
      caretBottom = caretTop + lh;
      rawLeft = canvasRect.left + 16 + colLen * cw - sLeft;
    }

    const spaceBelow = Math.max(0, viewH - caretBottom - 12);
    const spaceAbove = Math.max(0, caretTop - 12);
    let placeAbove = false;
    let availHeight = spaceBelow;

    if (spaceBelow < popupEstHeight && spaceAbove > spaceBelow) {
      placeAbove = true;
      availHeight = spaceAbove;
    }

    const clampedMaxHeight = Math.max(110, Math.min(268, Math.floor(availHeight)));
    const actualHeight = Math.min(popupEstHeight, clampedMaxHeight);
    let top = placeAbove ? (caretTop - actualHeight - 4) : (caretBottom + 4);
    top = Math.max(8, Math.min(Math.max(8, viewH - actualHeight - 8), top));
    const left = Math.max(8, Math.min(Math.max(8, viewW - popupWidth - 8), rawLeft));

    els.acPopup.style.width = `${popupWidth}px`;
    els.acPopup.style.maxHeight = `${clampedMaxHeight}px`;
    els.acPopup.style.top = `${Math.round(top)}px`;
    els.acPopup.style.left = `${Math.round(left)}px`;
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

    const selectedEl = els.acPopup.querySelector('.ac-item.selected');
    if (selectedEl) {
      const itemTop = selectedEl.offsetTop;
      const itemBottom = itemTop + selectedEl.offsetHeight;
      const viewTop = els.acPopup.scrollTop;
      const viewBottom = viewTop + els.acPopup.clientHeight;
      if (itemTop < viewTop) {
        els.acPopup.scrollTop = Math.max(0, itemTop - 4);
      } else if (itemBottom > viewBottom) {
        els.acPopup.scrollTop = itemBottom - els.acPopup.clientHeight + 4;
      }
    }
    if (els.editorStage && els.editorStage.scrollLeft !== 0) {
      els.editorStage.scrollLeft = 0;
    }

    els.acPopup.querySelectorAll('.ac-item').forEach((node) => {
      node.addEventListener('mousedown', (e) => {
        e.preventDefault();
        state.acIndex = Number(node.dataset.idx || 0);
        acceptAutocomplete();
      });
    });
  }

  /**
   * Move the highlight without rebuilding the whole popup (which would also
   * re-create every listener on each arrow key).
   */
  function updateAutocompleteSelection(previousIndex) {
    const items = els.acPopup.querySelectorAll('.ac-item');
    if (!items.length) {
      renderAutocompletePopup();
      return;
    }

    const previous = items[previousIndex];
    if (previous) previous.classList.remove('selected');

    const next = items[state.acIndex];
    if (!next) return;
    next.classList.add('selected');

    const itemTop = next.offsetTop;
    const itemBottom = itemTop + next.offsetHeight;
    const viewTop = els.acPopup.scrollTop;
    const viewBottom = viewTop + els.acPopup.clientHeight;
    if (itemTop < viewTop) {
      els.acPopup.scrollTop = Math.max(0, itemTop - 4);
    } else if (itemBottom > viewBottom) {
      els.acPopup.scrollTop = itemBottom - els.acPopup.clientHeight + 4;
    }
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
    clearTimeout(acTriggerTimer);
    acTriggerTimer = null;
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
      <div class="tab-item ${tab.id === state.activeTabId ? 'active' : ''}" data-id="${escapeHtml(tab.id)}" role="tab" aria-selected="${tab.id === state.activeTabId}" tabindex="${tab.id === state.activeTabId ? '0' : '-1'}" title="${escapeHtml(tab.title)} (Double-click to rename)">
        <span class="tab-title">${escapeHtml(tab.title)}</span>
        ${state.tabs.length > 1 ? `<span class="tab-close" data-close="${escapeHtml(tab.id)}">×</span>` : ''}
      </div>
    `).join('');

    els.scratchTabs.querySelectorAll('.tab-item').forEach((el) => {
      const id = el.dataset.id;
      el.addEventListener('click', (e) => {
        if (e.target.dataset.close) return closeTab(e.target.dataset.close);
        if (id !== state.activeTabId) switchTab(id);
      });
      el.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          if (id !== state.activeTabId) switchTab(id);
          return;
        }
        if (e.key === 'Delete') {
          e.preventDefault();
          closeTab(id);
          return;
        }
        if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(e.key)) return;
        e.preventDefault();
        const items = Array.from(els.scratchTabs.querySelectorAll('.tab-item'));
        const index = items.indexOf(el);
        let next = index;
        if (e.key === 'ArrowLeft') next = (index - 1 + items.length) % items.length;
        else if (e.key === 'ArrowRight') next = (index + 1) % items.length;
        else if (e.key === 'Home') next = 0;
        else if (e.key === 'End') next = items.length - 1;
        items[next]?.focus();
      });
      el.addEventListener('mousedown', (e) => {
        if (e.button === 1) e.preventDefault();
      });
      el.addEventListener('auxclick', (e) => {
        if (e.button === 1) {
          e.preventDefault();
          closeTab(id);
        }
      });
      el.addEventListener('dblclick', () => {
        const tab = state.tabs.find((t) => t.id === id);
        const title = el.querySelector('.tab-title');
        if (!tab || !title) return;
        const input = document.createElement('input');
        input.className = 'tab-rename-input';
        input.setAttribute('aria-label', 'Tab name');
        input.value = tab.title;
        title.replaceWith(input);
        function finish(commit) {
          if (!input.isConnected) return;
          if (commit && input.value.trim() && input.value.trim() !== tab.title) {
            tab.title = input.value.trim();
            scheduleSave();
          }
          input.removeEventListener('blur', commitRename);
          title.textContent = tab.title;
          el.title = tab.title + ' (Double-click to rename)';
          input.replaceWith(title);
          updateBreadcrumb();
        }
        const commitRename = () => finish(true);
        input.addEventListener('blur', commitRename);
        input.addEventListener('click', (e) => e.stopPropagation());
        input.addEventListener('keydown', (e) => {
          e.stopPropagation();
          if (e.key === 'Enter' || e.key === 'Escape') {
            e.preventDefault();
            finish(e.key === 'Enter');
          }
        });
        input.focus();
        input.select();
      });
    });
    els.scratchTabs.querySelector('.tab-item.active')?.scrollIntoView({
      block: 'nearest',
      inline: 'nearest'
    });
    updateBreadcrumb();
  }

  function saveTabOutputState(tabId) {
    if (!tabId) return;
    tabOutputs.set(tabId, {
      lastResult: state.lastResult,
      magicByLine: state.magicByLine,
      errorLine: state.errorLine
    });
  }

  function restoreTabOutputState(tabId) {
    const saved = tabOutputs.get(tabId);
    if (saved && saved.lastResult) {
      state.lastResult = saved.lastResult;
      state.magicByLine = saved.magicByLine || {};
      state.errorLine = saved.errorLine || null;
      output.renderOutput(saved.lastResult);
    } else {
      state.lastResult = null;
      state.magicByLine = {};
      state.errorLine = null;
      output.clearOutput('Ready to evaluate', 'Run your PHP or Laravel code to inspect return values, inline //? results, and SQL queries.');
    }
  }

  function switchTab(id) {
    const cur = getActiveTab();
    if (cur) {
      cur.code = getEditorValue();
      saveTabOutputState(cur.id);
    }
    closeAutocomplete();
    clearTimeout(autoRunTimer);
    autoRunTimer = null;
    state.activeTabId = id;
    const next = getActiveTab();
    if (next) {
      setEditorValue(next.code ?? "<?php\n\n", true);
      state.activeCursorLine = 1;
      restoreTabOutputState(next.id);
      renderEditorOverlay();
      els.scratchTabs.querySelectorAll('.tab-item').forEach((item) => {
        const isActive = item.dataset.id === next.id;
        item.classList.toggle('active', isActive);
        item.setAttribute('aria-selected', String(isActive));
        item.setAttribute('tabindex', isActive ? '0' : '-1');
      });
      els.scratchTabs.querySelector('.tab-item.active')?.scrollIntoView({
        block: 'nearest',
        inline: 'nearest'
      });
      updateBreadcrumb();
      scheduleSave();
    }
  }

  function addTab(title = null, code = null) {
    const cur = getActiveTab();
    if (cur) {
      cur.code = getEditorValue();
      saveTabOutputState(cur.id);
    }
    closeAutocomplete();
    clearTimeout(autoRunTimer);
    autoRunTimer = null;
    const id = 'tab-' + Date.now();
    state.tabs.push({
      id,
      title: title || `Scratch ${state.tabs.length + 1}`,
      code: code ?? "<?php\n\n"
    });
    state.activeTabId = id;
    setEditorValue(getActiveTab().code, true);
    state.activeCursorLine = 1;
    restoreTabOutputState(id);
    renderTabs();
    renderEditorOverlay();
    focusEditor();
    scheduleSave();
  }

  function closeTab(id) {
    if (state.tabs.length <= 1) return;
    const idx = state.tabs.findIndex((t) => t.id === id);
    if (idx === -1) return;
    const closingActive = state.activeTabId === id;
    tabOutputs.delete(id);
    state.tabs.splice(idx, 1);
    if (closingActive) {
      closeAutocomplete();
      clearTimeout(autoRunTimer);
      autoRunTimer = null;
      state.activeTabId = state.tabs[Math.max(0, idx - 1)].id;
      setEditorValue(getActiveTab().code, true);
      state.activeCursorLine = 1;
      restoreTabOutputState(state.activeTabId);
    }
    renderTabs();
    renderEditorOverlay();
    scheduleSave();
  }

  function resetSaveBaseline() {
    savedBaseline.tabs = {};
    for (const tab of state.tabs) savedBaseline.tabs[tab.id] = JSON.stringify(tab);
    savedBaseline.preferences = {};
    for (const [key, value] of Object.entries(state.preferences)) savedBaseline.preferences[key] = JSON.stringify(value);
    savedBaseline.snippets = {};
    for (const snippet of state.savedSnippets) savedBaseline.snippets[snippet.id] = JSON.stringify(snippet);
  }

  function buildStatePatch() {
    const current = getActiveTab();
    if (current) current.code = getEditorValue();

    const changedTabs = state.tabs.filter((tab) => savedBaseline.tabs[tab.id] !== JSON.stringify(tab));
    const changedSnippets = state.savedSnippets.filter((snippet) => savedBaseline.snippets[snippet.id] !== JSON.stringify(snippet));
    const preferences = {};
    for (const [key, value] of Object.entries(state.preferences)) {
      if (savedBaseline.preferences[key] !== JSON.stringify(value)) preferences[key] = value;
    }

    const currentTabIds = new Set(state.tabs.map((tab) => tab.id));
    const currentSnippetIds = new Set(state.savedSnippets.map((snippet) => snippet.id));
    const removedTabIds = Object.keys(savedBaseline.tabs).filter((id) => !currentTabIds.has(id));
    const removedSnippetIds = Object.keys(savedBaseline.snippets).filter((id) => !currentSnippetIds.has(id));

    // Per-entity timestamps let the server drop a late-arriving older save.
    const stamp = Date.now();
    const changes = {
      tabs: changedTabs.map((tab) => ({ ...tab, updatedAt: stamp })),
      removedTabIds,
      activeTabId: state.activeTabId,
      savedSnippets: changedSnippets.map((snippet) => ({ ...snippet, updatedAt: stamp })),
      removedSnippetIds,
      preferences
    };
    // Idempotent one-way marker: defaults were applied, never apply them again.
    if (state.defaultsSeeded) changes.defaultsSeeded = true;

    return { baseRev: state.rev, changes };
  }

  function scheduleSave() {
    // Never write before the initial state was loaded: saving defaults over
    // the user's real tabs is exactly the data loss this guard prevents.
    if (!state.loaded) return;
    editSeq++;
    dirty = true;
    clearTimeout(saveTimer);
    saveTimer = setTimeout(() => {
      saveTimer = null;
      enqueueSave();
    }, 450);
  }

  function enqueueSave(options = {}) {
    if (!state.loaded) return Promise.resolve();
    // Serialize saves: without this, an older debounced snapshot can land
    // after a newer one and overwrite it.
    if (saveInFlight) {
      saveQueued = true;
      return saveInFlight;
    }
    saveInFlight = performSave(Boolean(options.keepalive)).finally(() => {
      saveInFlight = null;
      if (saveQueued) {
        saveQueued = false;
        enqueueSave();
      }
    });
    return saveInFlight;
  }

  async function performSave(keepalive) {
    const seq = editSeq;
    let patch;
    try {
      patch = buildStatePatch();
    } catch (err) {
      console.warn('Could not build state patch:', err);
      return;
    }

    try {
      const res = await api('/api/state', 'POST', patch, null, keepalive);
      if (!res || res.ok === false) {
        throw new Error((res && res.error) || 'State save failed');
      }
      if (res.state && typeof res.state.rev === 'number') state.rev = res.state.rev;
      // If edits happened while this request was in flight, keep the baseline
      // stale so the next save re-sends them (merging is idempotent).
      if (seq === editSeq) {
        resetSaveBaseline();
        dirty = false;
      }
      saveFailures = 0;
    } catch (err) {
      saveFailures++;
      const delay = Math.min(10000, 500 * 2 ** Math.min(saveFailures, 5));
      clearTimeout(saveRetryTimer);
      saveRetryTimer = setTimeout(() => enqueueSave(), delay);
      if (saveFailures === 1) showToast('Could not save changes - retrying…');
      console.warn('State save failed:', err);
    }
  }

  function flushSaveNow() {
    if (!state.loaded) return;
    if (!saveTimer && !saveRetryTimer && !dirty && !saveInFlight) return;
    if (saveTimer) {
      clearTimeout(saveTimer);
      saveTimer = null;
    }
    if (saveRetryTimer) {
      clearTimeout(saveRetryTimer);
      saveRetryTimer = null;
    }
    if (!saveInFlight) {
      enqueueSave({ keepalive: true });
      return;
    }
    if (!dirty) return;
    // A request is already in flight and may not survive the unload: send the
    // latest snapshot too. The server merge keeps the newer write per entity.
    try {
      const patch = buildStatePatch();
      api('/api/state', 'POST', patch, null, true).catch(() => {});
    } catch (err) {
      console.warn('Could not flush state:', err);
    }
  }

  window.addEventListener('pagehide', flushSaveNow);
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'hidden') flushSaveNow();
  });

  // ---------------------------------------------------------------------------
  // Execution & Output Cards
  // ---------------------------------------------------------------------------
  function topLevelImports(code) {
    // Ignore literals and comments when tracking scope and import boundaries.
    const trivia = /<<<[ \t]*['"]?([A-Za-z_]\w*)['"]?[^\n]*\n[\s\S]*?^[ \t]*\1\b|'(?:\\[\s\S]|[^'\\])*'|"(?:\\[\s\S]|[^"\\])*"|\x60(?:\\[\s\S]|[^\x60\\])*\x60|\/\*[\s\S]*?(?:\*\/|(?![\s\S]))|\/\/[^\n]*|#(?!\[)[^\n]*/gm;
    const masked = code.replace(trivia, (value) => ' '.repeat(value.length));
    const tokens = /\bnamespace\s*[\w\\]*\s*\{|\buse\b|[{}]/gi;
    const imports = new Map();
    let depth = 0;
    let namespaceDepth = 0;
    for (let match; (match = tokens.exec(masked));) {
      const token = match[0].toLowerCase();
      if (token.endsWith('{')) {
        depth++;
        if (token !== '{') namespaceDepth = depth;
      } else if (token === '}') {
        if (depth === namespaceDepth) namespaceDepth = 0;
        depth--;
      } else if (depth === namespaceDepth) {
        const end = masked.indexOf(';', tokens.lastIndex);
        if (end < 0) break;
        const declaration = masked.slice(tokens.lastIndex, end).trim();
        if (!/^[\\\w\x80-\uffff]/.test(declaration) || declaration.includes('(')) continue;
        const key = declaration.replace(/\s*([\\{},])\s*/g, '$1').replace(/\s+/g, ' ');
        imports.set(key, code.slice(match.index, end + 1));
        tokens.lastIndex = end + 1;
      }
    }
    return imports;
  }

  function executeSelectedCode() {
    closeAutocomplete();
    const code = getEditorValue();
    const selected = monacoEditor
      ? monacoEditor.getModel().getValueInRange(monacoEditor.getSelection())
      : code.slice(els.codeInput.selectionStart, els.codeInput.selectionEnd);
    if (!selected.trim()) return showToast('Select some PHP code first');

    const existing = topLevelImports(selected);
    const missing = [...topLevelImports(code)]
      .filter(([key]) => !existing.has(key))
      .map(([, statement]) => statement);
    const tag = /^\s*<\?(?:php\b|=)/i.exec(selected);
    let snippet = selected;
    if (!tag || missing.length) {
      const body = tag ? selected.slice(tag[0].length) : selected;
      snippet = ['<?php', ...missing, body].join('\n');
    }
    const [start] = getSelectionOffsets();
    const lineOffset = code.slice(0, start).split('\n').length - 1
      + selected.split('\n').length - snippet.split('\n').length;
    executeCode(false, snippet, lineOffset);
  }

  async function cancelActiveRun() {
    pendingAutoRun = false;
    clearTimeout(autoRunTimer);
    const id = activeRunId;
    if (id) api('/api/cancel', 'POST', { runId: id }).catch(() => {});
    if (activeAbortController) activeAbortController.abort();
  }

  async function executeCode(isAuto = false, codeOverride = null, lineOffset = 0) {
    if (state.isRunning) {
      if (isAuto) pendingAutoRun = true;
      else cancelActiveRun();
      return;
    }
    if (!isAuto) pendingAutoRun = false;
    const code = codeOverride ?? getEditorValue();

    // Prevent executing empty PHP scripts (`<?php` + comments/whitespace only)
    if (isEffectivelyEmptyPhp(code)) {
      state.magicByLine = {};
      state.errorLine = null;
      renderEditorOverlay();
      if (!isAuto) {
        state.lastResult = null;
        output.clearOutput('Nothing to evaluate', 'Write a PHP expression or Laravel query first.');
        showToast('Write some PHP code first');
      }
      return;
    }

    const runTabId = state.activeTabId;
    activeRunId = 'bt_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 8);
    activeAbortController = new AbortController();
    state.isRunning = true;
    $('runBtnLabel').textContent = 'Stop';
    els.btnRun.title = 'Stop execution';
    els.btnRun.classList.add('running');
    els.runIconPlay.style.display = 'none';
    els.runSpinner.style.display = 'inline-block';

    try {
      const res = await api('/api/execute', 'POST', {
        runId: activeRunId,
        code,
        driver: state.preferences.driver,
        projectPath: state.preferences.projectPath,
        phpBinary: state.preferences.phpBinary,
        dockerContainer: state.preferences.dockerContainer,
        dockerWorkdir: state.preferences.dockerWorkdir,
        rollback: state.preferences.rollbackTransaction,
        recordHistory: !isAuto
      }, activeAbortController.signal);

      // HTTP-level failures (403/422/500) have no execution metadata; real
      // PHP errors do, and must still be rendered as a result.
      if (!res || (res.error && !res.meta)) {
        throw new Error((res && res.error) || 'Execution failed');
      }

      if (res.is_empty) {
        tabOutputs.delete(runTabId);
        if (state.activeTabId === runTabId) {
          state.lastResult = null;
          state.magicByLine = {};
          state.errorLine = null;
          renderEditorOverlay();
        }
        return;
      }

      // The runner reports lines in the submitted snippet, including prepended imports.
      const editorLine = (line) => Math.max(1, Number(line) + lineOffset);
      if (lineOffset) {
        if (res.exception?.line) res.exception.line = editorLine(res.exception.line);
        for (const dump of res.dumps || []) {
          if (dump.line) dump.line = editorLine(dump.line);
        }
      }
      const executedLines = code.split('\n');
      const nextMagic = {};
      for (const m of (res.magic || [])) {
        nextMagic[editorLine(m.line)] = {
          ...m,
          sourceText: (executedLines[m.line - 1] || '').trim()
        };
      }
      const nextErrLine = res.exception ? Number(res.exception.line || 1) : null;

      if (state.tabs.some((t) => t.id === runTabId)) {
        tabOutputs.set(runTabId, {
          lastResult: res,
          magicByLine: nextMagic,
          errorLine: nextErrLine
        });
      }

      if (state.activeTabId === runTabId) {
        state.lastResult = res;
        state.magicByLine = nextMagic;
        state.errorLine = nextErrLine;
        renderEditorOverlay();
        output.renderOutput(res);
      }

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
      showToast(err?.name === 'AbortError' ? 'Execution cancelled' : err?.message || 'Failed to reach local runner');
    } finally {
      activeRunId = null;
      activeAbortController = null;
      state.isRunning = false;
      $('runBtnLabel').textContent = 'Run';
      els.btnRun.title = 'Run Code (Cmd + Enter)';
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
    tabOutputs.delete(state.activeTabId);
    state.lastResult = null;
    state.magicByLine = {};
    state.errorLine = null;
    output.clearOutput();
    renderEditorOverlay();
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
    return 'PHP Playground';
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
      const selectedBin = state.phpBinaries.find((b) => b.path === state.preferences.phpBinary) || state.phpBinaries[0];
      const ver = selectedBin?.version ? selectedBin.version.split('.').slice(0, 2).join('.') : '';
      els.envDot.className = 'status-dot';
      els.envLabel.textContent = ver ? `PHP ${ver} Playground` : 'PHP Playground';
      return;
    }

    const name = currentTargetShortName();
    els.envDot.className = info.is_laravel ? 'status-dot laravel' : 'status-dot';
    els.envLabel.textContent = info.is_laravel
      ? `${name} · Laravel ${info.laravel_version}`
      : name;
  }

  async function introspectTarget(notify = false, refresh = false) {
    const seq = ++introspectSeq;
    const isDocker = state.preferences.driver === 'docker';
    const isConnected = isDocker ? Boolean(state.preferences.dockerContainer) : Boolean(state.preferences.projectPath);
    if (els.modelFilterBar) {
      els.modelFilterBar.hidden = !isConnected;
    }
    if (!isConnected) {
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
        dockerWorkdir: state.preferences.dockerWorkdir,
        refresh
      });
      if (seq !== introspectSeq) return false;
      if (!info || info.ok === false || info.error) {
        throw new Error((info && info.error) || 'Introspection failed');
      }
      state.introspection = info;
      const count = (info.models || []).length;
      els.badgeModels.style.display = count > 0 ? 'inline-block' : 'none';
      els.badgeModels.textContent = String(count);
      updateEnvPill();
      renderModelsPanel();
      if (notify) {
        showToast(`Indexed ${count} models, ${(info.enums || []).length} enums & ${(info.classes || []).length} classes`);
      }
      return true;
    } catch (err) {
      if (seq !== introspectSeq) return false;
      if (notify) showToast(err.message);
      updateEnvPill();
      return false;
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
  function renderRecentProjects() {
    if (!els.recentProjectsRow) return;
    const recents = (state.recentProjects || []).filter((r) => r && ((r.driver === 'local' && r.projectPath) || (r.driver === 'docker' && r.dockerContainer)));
    if (!recents.length) {
      els.recentProjectsRow.style.display = 'none';
      els.recentProjectsRow.innerHTML = '';
      return;
    }
    els.recentProjectsRow.style.display = 'flex';
    els.recentProjectsRow.innerHTML = recents.slice(0, 6).map((r, idx) => `
      <button class="schema-chip recent-chip" data-idx="${idx}" type="button" title="${escapeHtml(r.label || r.projectPath || r.dockerContainer)}">Recent: ${escapeHtml(r.driver === 'docker' ? `Docker · ${r.dockerContainer}` : (r.projectPath.split('/').filter(Boolean).pop() || r.projectPath))}</button>
    `).join('');
    els.recentProjectsRow.querySelectorAll('.recent-chip').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const entry = recents[Number(btn.dataset.idx || 0)];
        if (!entry) return;
        if (entry.driver === 'docker') {
          state.preferences.driver = 'docker';
          state.preferences.dockerContainer = entry.dockerContainer || '';
          state.preferences.dockerWorkdir = entry.dockerWorkdir || '/var/www/html';
          els.envModal.style.display = 'none';
          scheduleSave();
          await introspectTarget(true);
        } else {
          await applyLocalProject(entry.projectPath);
        }
      });
    });
  }

  async function openEnvModal() {
    if (state.preferences.driver === 'docker') setEnvModalMode('docker');
    else if (state.preferences.projectPath) setEnvModalMode('local');
    else setEnvModalMode('playground');

    renderRecentProjects();
    els.envModal.style.display = 'flex';
    if (state.envModalMode === 'local') {
      await browseToPath(state.preferences.projectPath || '');
    } else if (state.envModalMode === 'docker') {
      await refreshContainersList();
    }
  }

  function setEnvModalMode(mode) {
    closeOpenCustomSelects(false);
    state.envModalMode = mode;
    els.segModePlayground.classList.toggle('active', mode === 'playground');
    els.segModeLocal.classList.toggle('active', mode === 'local');
    els.segModeDocker.classList.toggle('active', mode === 'docker');

    els.sectionPhpBin.style.display = mode === 'docker' ? 'none' : 'flex';
    if (els.sectionPlayground) {
      els.sectionPlayground.style.display = mode === 'playground' ? 'flex' : 'none';
    }
    els.sectionLocalFolder.style.display = mode === 'local' ? 'flex' : 'none';
    els.sectionDocker.style.display = mode === 'docker' ? 'flex' : 'none';
  }

  async function browseToPath(targetPath, syncInput = true) {
    let res;
    try {
      res = await api('/api/fs/browse', 'POST', { path: targetPath });
    } catch (err) {
      showToast(err?.message || 'Could not browse the filesystem');
      return false;
    }
    state.browserCurrentPath = res.current || targetPath || '/';
    state.browserParentPath = res.parent || null;
    els.btnParentDir.disabled = !state.browserParentPath;

    if (syncInput) {
      els.manualPathInput.value = state.browserCurrentPath;
    }
    els.browserCurrentPath.textContent = state.browserCurrentPath;
    els.browserLaravelBadge.style.display = res.is_laravel ? 'inline-block' : 'none';

    const shortcuts = res.shortcuts || [];
    els.folderShortcuts.style.display = shortcuts.length ? 'flex' : 'none';
    els.folderShortcuts.innerHTML = shortcuts.map((sc) =>
      `<button class="schema-chip sc-btn" data-path="${escapeHtml(sc.path)}" type="button">${escapeHtml(sc.label || sc.path)}</button>`
    ).join('');
    els.folderShortcuts.querySelectorAll('.sc-btn').forEach((b) => {
      b.addEventListener('click', () => browseToPath(b.dataset.path, true));
    });

    if (!res.ok && res.error) {
      els.browserDirList.innerHTML = `<div style="padding:24px 16px;text-align:center;color:var(--fg-muted);">${escapeHtml(res.error)}</div>`;
      return false;
    }

    const folderSvg = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path></svg>';
    const dirs = res.directories || [];
    els.browserDirList.innerHTML = dirs.length
      ? dirs.map((d) => `
          <div class="dir-row" data-path="${escapeHtml(d.path)}">
            <span class="dir-row-left">${folderSvg}<span>${escapeHtml(d.name)}</span></span>
            <span class="dir-row-actions">
              ${d.is_laravel ? '<span class="badge-laravel">Laravel</span>' : ''}
              <button class="btn-ghost-sm btn-dir-connect" data-path="${escapeHtml(d.path)}" type="button">Connect</button>
            </span>
          </div>
        `).join('')
      : `<div style="padding:28px 16px;text-align:center;color:var(--fg-muted);">${res.is_laravel ? 'Ready to connect this Laravel project folder.' : 'No subdirectories in this folder.'}</div>`;

    els.browserDirList.querySelectorAll('.dir-row').forEach((row) => {
      row.addEventListener('click', () => browseToPath(row.dataset.path, true));
    });
    els.browserDirList.querySelectorAll('.btn-dir-connect').forEach((btn) => {
      btn.addEventListener('click', (e) => {
        e.stopPropagation();
        applyLocalProject(btn.dataset.path);
      });
    });
    return true;
  }

  function openAboutModal() {
    if (!els.aboutModal) return;
    els.aboutModal.style.display = 'flex';
    (els.btnCloseAboutModal || els.btnAboutDone)?.focus();
  }

  function closeAboutModal() {
    if (!els.aboutModal) return;
    els.aboutModal.style.display = 'none';
  }

  async function applyLocalProject(path) {
    state.preferences.driver = 'local';
    state.preferences.projectPath = path;
    els.envModal.style.display = 'none';
    scheduleSave();
    await introspectTarget(true);
  }

  async function refreshContainersList() {
    // Explicit user refresh: bypass the short server-side container cache.
    let res;
    try {
      res = await api('/api/containers?refresh=1');
    } catch (err) {
      showToast(err?.message || 'Could not list Docker containers');
      return;
    }
    if (!res || res.ok === false) {
      showToast((res && res.error) || 'Could not list Docker containers');
      return;
    }
    state.dockerAvailable = Boolean(res.available);
    state.containers = res.containers || [];
    els.dockerContainerSelect.innerHTML = state.containers.length
      ? state.containers.map((c) => `<option value="${escapeHtml(c.name)}">${escapeHtml(c.name)} (${escapeHtml(c.image)})</option>`).join('')
      : `<option value="">${state.dockerAvailable ? 'No running containers' : 'Docker daemon is not running'}</option>`;
    if (state.preferences.dockerContainer) {
      els.dockerContainerSelect.value = state.preferences.dockerContainer;
    }
    dockerContainerSelectUI.sync();
  }

  // ---------------------------------------------------------------------------
  // Snippets & History Slide-over Drawer
  // ---------------------------------------------------------------------------
  function exportSnippets() {
    const data = { version: 1, exportedAt: new Date().toISOString(), snippets: state.savedSnippets };
    const blob = new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = 'better-tinker-snippets.json';
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }

  async function importSnippets(event) {
    const input = event.currentTarget;
    const file = input.files[0];
    if (!file) return;
    try {
      const parsed = JSON.parse(await file.text());
      const entries = Array.isArray(parsed) ? parsed : parsed?.snippets;
      if (!Array.isArray(entries)) throw new Error();
      const key = ({ title, code }) => JSON.stringify([title, code]);
      const known = new Set(state.savedSnippets.map(key));
      let count = 0;
      for (const entry of entries) {
        if (typeof entry?.title !== 'string' || !entry.title.trim()
          || typeof entry.code !== 'string' || !entry.code.trim() || known.has(key(entry))) continue;
        known.add(key(entry));
        const id = 'snip-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2);
        state.savedSnippets.push({ id, title: entry.title, code: entry.code });
        count++;
      }
      scheduleSave();
      els.librarySearchInput.value = '';
      els.btnLibSnippets.click();
      showToast('Imported ' + count + (count === 1 ? ' snippet' : ' snippets'));
    } catch (_) {
      showToast('Invalid snippets file');
    } finally {
      input.value = '';
    }
  }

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
    document.querySelector('meta[name="theme-color"]').content = isDark ? '#050608' : '#e4e6eb';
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
    scheduleOverlayRender();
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
      if (e.defaultPrevented) return;
      if ((e.metaKey || e.ctrlKey) && e.shiftKey && e.key === 'Enter') {
        e.preventDefault();
        executeSelectedCode();
      } else if ((e.metaKey || e.ctrlKey) && (e.key.toLowerCase() === 'k' || (e.shiftKey && e.key.toLowerCase() === 'p'))) {
        if (
          els.envModal.style.display !== 'none'
          || els.snippetModal.style.display !== 'none'
          || (els.aboutModal && els.aboutModal.style.display !== 'none')
        ) return;
        e.preventDefault();
        if (els.paletteModal.style.display !== 'none') closePalette();
        else openPalette();
      } else if (e.key === 'Escape' && els.paletteModal.style.display !== 'none') {
        e.preventDefault();
        closePalette();
      } else if (
        e.key === 'Escape'
        && els.paletteModal.style.display === 'none'
        && els.envModal.style.display === 'none'
        && els.snippetModal.style.display === 'none'
        && (!els.aboutModal || els.aboutModal.style.display === 'none')
        && els.libraryDrawer.style.display !== 'none'
      ) {
        e.preventDefault();
        els.libraryDrawer.style.display = 'none';
        els.btnLibraryToggle.classList.remove('active');
        focusEditor();
      }
    });

    // Accessible modals: remember the last focus outside any modal, trap Tab
    // inside the open one, close env/snippet with Escape, and restore focus.
    let lastFocusedOutsideModal = null;
    document.addEventListener('focusin', (event) => {
      if (event.target instanceof Element && !event.target.closest('.modal-backdrop')) {
        lastFocusedOutsideModal = event.target;
      }
    });

    for (const modal of [els.paletteModal, els.envModal, els.snippetModal, els.aboutModal]) {
      if (!modal) continue;
      let wasVisible = modal.style.display !== 'none';
      new MutationObserver(() => {
        const visible = modal.style.display !== 'none';
        if (visible === wasVisible) return;
        wasVisible = visible;
        if (!visible && modal === els.envModal) {
          closeOpenCustomSelects(false);
        }
        const anyModalVisible = [els.paletteModal, els.envModal, els.snippetModal, els.aboutModal]
          .some((m) => m && m.style.display !== 'none');
        if (!visible && !anyModalVisible && lastFocusedOutsideModal && document.contains(lastFocusedOutsideModal)) {
          if (lastFocusedOutsideModal === els.codeInput || (els.monacoContainer && els.monacoContainer.contains(lastFocusedOutsideModal))) {
            focusEditor();
          } else {
            lastFocusedOutsideModal.focus();
          }
        }
      }).observe(modal, { attributes: true, attributeFilter: ['style'] });
    }

    window.addEventListener('keydown', (e) => {
      const openModal = [els.paletteModal, els.envModal, els.snippetModal, els.aboutModal]
        .filter((modal) => modal && modal.style.display !== 'none')
        .pop();
      if (!openModal) return;

      if (e.key === 'Escape' && closeOpenCustomSelects(true)) {
        e.preventDefault();
        return;
      }

      if (e.key === 'Escape' && openModal !== els.paletteModal) {
        e.preventDefault();
        openModal.style.display = 'none';
        return;
      }

      if (e.key !== 'Tab') return;
      const focusable = Array.from(openModal.querySelectorAll(
        'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
      )).filter((node) => node.offsetParent !== null);
      if (focusable.length === 0) return;

      const first = focusable[0];
      const last = focusable[focusable.length - 1];
      if (!openModal.contains(document.activeElement)) {
        e.preventDefault();
        (e.shiftKey ? last : first).focus();
      } else if (e.shiftKey && document.activeElement === first) {
        e.preventDefault();
        last.focus();
      } else if (!e.shiftKey && document.activeElement === last) {
        e.preventDefault();
        first.focus();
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
        updatePaletteSelection(true);
      } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        state.paletteIndex = (state.paletteIndex - 1 + state.paletteItems.length) % state.paletteItems.length;
        updatePaletteSelection(true);
      } else if (e.key === 'Enter') {
        e.preventDefault();
        const chosen = state.paletteItems[state.paletteIndex];
        closePalette(false);
        chosen?.run();
      }
    });

    els.codeInput.addEventListener('input', () => {
      onEditorChanged();
      ensureCaretVisible();
      scheduleAutocomplete();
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
        if (e.shiftKey) return; // Hand selection execution to the global shortcut.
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
          const prevIndex = state.acIndex;
          state.acIndex = (state.acIndex + 1) % state.acItems.length;
          updateAutocompleteSelection(prevIndex);
          return;
        }
        if (e.key === 'ArrowUp') {
          e.preventDefault();
          const prevIndex = state.acIndex;
          state.acIndex = (state.acIndex - 1 + state.acItems.length) % state.acItems.length;
          updateAutocompleteSelection(prevIndex);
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
      if (!state.preferences.autoRun) {
        clearTimeout(autoRunTimer);
        autoRunTimer = null;
        pendingAutoRun = false;
      }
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
    $('btnExportSnippets').addEventListener('click', exportSnippets);
    $('btnImportSnippets').addEventListener('click', () => $('snippetImportInput').click());
    $('snippetImportInput').addEventListener('change', importSnippets);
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
    els.librarySearchInput.addEventListener('input', debounce(renderLibraryDrawer, 120));

    els.btnRefreshIntrospection.addEventListener('click', async (e) => {
      const button = e.currentTarget;
      const prefs = state.preferences;
      if (!(prefs.driver === 'docker' ? prefs.dockerContainer : prefs.projectPath)) {
        showToast('Connect a project first');
        return;
      }
      button.disabled = true;
      try {
        const refreshed = await introspectTarget(false, true);
        showToast(refreshed ? 'Project schema refreshed' : 'Project schema refresh failed');
      } finally {
        button.disabled = false;
      }
    });

    // About Modal
    els.btnOpenAboutModal?.addEventListener('click', openAboutModal);
    els.btnCloseAboutModal?.addEventListener('click', closeAboutModal);
    els.btnAboutDone?.addEventListener('click', closeAboutModal);
    els.aboutModal?.addEventListener('click', (e) => {
      if (e.target === els.aboutModal) closeAboutModal();
    });

    // Environment Modal
    els.btnOpenEnvModal.addEventListener('click', openEnvModal);
    els.btnCloseEnvModal.addEventListener('click', () => (els.envModal.style.display = 'none'));
    els.envModal.addEventListener('click', (e) => {
      if (e.target === els.envModal) els.envModal.style.display = 'none';
    });

    els.segModePlayground.addEventListener('click', () => {
      setEnvModalMode('playground');
    });
    if (els.btnApplyPlayground) {
      els.btnApplyPlayground.addEventListener('click', async () => {
        state.preferences.driver = 'local';
        state.preferences.projectPath = '';
        els.envModal.style.display = 'none';
        scheduleSave();
        await introspectTarget();
      });
    }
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
      if (typed.startsWith('/') || typed === '~' || typed.startsWith('~/')) {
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
    els.btnSelectCurrentDir.addEventListener('click', async () => {
      const target = els.manualPathInput.value.trim() || state.browserCurrentPath;
      if (!target) {
        showToast('Enter or select a folder path first');
        return;
      }
      if (target.startsWith('~')) {
        const browsed = await browseToPath(target, true);
        if (browsed && state.browserCurrentPath) {
          applyLocalProject(state.browserCurrentPath);
        }
        return;
      }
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
      await introspectTarget(true);
    });

    // Save Snippet
    els.btnSaveSnippet.addEventListener('click', () => {
      els.snippetTitleInput.value = '';
      els.snippetModal.style.display = 'flex';
      els.snippetTitleInput.focus();
    });
    els.btnCloseSnippetModal.addEventListener('click', () => (els.snippetModal.style.display = 'none'));
    els.snippetModal.addEventListener('click', (e) => {
      if (e.target === els.snippetModal) els.snippetModal.style.display = 'none';
    });
    els.snippetTitleInput.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') {
        e.preventDefault();
        els.btnConfirmSaveSnippet.click();
      }
    });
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

    els.btnCopyResult.addEventListener('click', async () => {
      if (!state.lastResult) return;
      try {
        await navigator.clipboard.writeText(JSON.stringify(state.lastResult, null, 2));
        showToast('Copied JSON output');
      } catch {
        showToast('Could not copy to clipboard');
      }
    });

    // Output Tabs
    document.querySelectorAll('.out-tab').forEach((btn) => {
      btn.addEventListener('click', () => {
        const panel = btn.dataset.panel;
        document.querySelectorAll('.out-tab').forEach((b) => {
          b.classList.toggle('active', b === btn);
          b.setAttribute('aria-selected', String(b === btn));
        });
        document.querySelectorAll('.insp-panel').forEach((p) => p.classList.toggle('active', p.id === `panel-${panel}`));
      });
    });

    els.modelSearchInput.addEventListener('input', debounce(renderModelsPanel, 120));

    // Split Resizer (respects both manual vertical split and responsive <=760px stack)
    const narrowWorkspaceMedia = typeof window.matchMedia === 'function'
      ? window.matchMedia('(max-width: 760px)')
      : null;
    const isStackedSplit = () => state.preferences.splitDirection === 'vertical'
      || Boolean(narrowWorkspaceMedia && narrowWorkspaceMedia.matches);

    if (narrowWorkspaceMedia && typeof narrowWorkspaceMedia.addEventListener === 'function') {
      narrowWorkspaceMedia.addEventListener('change', () => {
        els.editorPane.style.width = '';
        els.editorPane.style.height = '';
        syncCanvasDimensions();
      });
    }

    let dragging = false;
    const stopDrag = () => {
      if (!dragging) return;
      dragging = false;
      els.splitDivider.classList.remove('dragging');
      document.body.style.userSelect = '';
      syncCanvasDimensions();
    };
    els.splitDivider.addEventListener('pointerdown', (e) => {
      if (e.button !== undefined && e.button !== 0) return;
      dragging = true;
      els.splitDivider.classList.add('dragging');
      document.body.style.userSelect = 'none';
      if (typeof els.splitDivider.setPointerCapture === 'function' && e.pointerId !== undefined) {
        try {
          els.splitDivider.setPointerCapture(e.pointerId);
        } catch {
        }
      }
    });
    window.addEventListener('pointermove', (e) => {
      if (!dragging) return;
      const rect = els.workspaceSplit.getBoundingClientRect();
      if (isStackedSplit()) {
        if (rect.height <= 0) return;
        const pct = Math.max(20, Math.min(80, ((e.clientY - rect.top) / rect.height) * 100));
        els.editorPane.style.height = `${pct}%`;
      } else {
        if (rect.width <= 0) return;
        const pct = Math.max(25, Math.min(75, ((e.clientX - rect.left) / rect.width) * 100));
        els.editorPane.style.width = `${pct}%`;
      }
      syncCanvasDimensions();
    });
    window.addEventListener('pointerup', stopDrag);
    window.addEventListener('pointercancel', stopDrag);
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

  function showBootError(err) {
    console.error('Better Tinker failed to start:', err);
    if (document.getElementById('bootError')) return;
    const overlay = document.createElement('div');
    overlay.id = 'bootError';
    overlay.className = 'boot-error';
    overlay.innerHTML = `
      <div class="boot-error-card" role="alert">
        <h2>Could not connect to Better Tinker</h2>
        <p>${escapeHtml(err && err.message ? err.message : 'The server did not respond.')}</p>
        <p class="boot-error-hint">Your saved tabs were not changed. Make sure the server is running, then retry.</p>
        <button type="button" class="btn-primary-sm" id="bootErrorRetry">Retry</button>
      </div>`;
    overlay.querySelector('#bootErrorRetry').addEventListener('click', () => location.reload());
    document.body.appendChild(overlay);
  }

  async function init() {
    try {
      // Start the status request in parallel with Monaco initialization.
      const [res] = await Promise.all([api('/api/status'), initMonacoEditor()]);
      bindEvents();

      if (!res || res.ok === false) {
        throw new Error((res && res.error) || 'The server did not return application status.');
      }

      if (els.aboutVersion && res.app?.version) els.aboutVersion.textContent = 'v' + res.app.version;
      if (els.aboutPhpVersion && res.app?.server_php) els.aboutPhpVersion.textContent = 'PHP ' + res.app.server_php;
      if (els.aboutRuntimeMode) els.aboutRuntimeMode.textContent = res.app?.running_in_docker ? 'Docker Container' : 'Local Server';

      state.phpBinaries = res.php_binaries || [];
      state.phpSymbols = { functions: [], classes: [], constants: [] };
      // The symbol table is large; fetch it lazily so the first paint is not blocked.
      const symbolsUnavailable = (err) => {
        // Do not fail silently: without symbols autocomplete is heavily limited.
        console.warn('Symbol table unavailable, autocomplete will be limited:', err);
        showToast('IntelliSense symbols unavailable - autocomplete is limited');
      };
      api('/api/symbols')
        .then((symbols) => {
          if (symbols && symbols.php_symbols) state.phpSymbols = symbols.php_symbols;
          else symbolsUnavailable(symbols);
        })
        .catch(symbolsUnavailable);
      state.dockerAvailable = Boolean(res.docker?.available);
      state.containers = res.docker?.containers || [];

      const st = res.state || {};
      state.tabs = Array.isArray(st.tabs) && st.tabs.length ? st.tabs : [{ id: 'tab-1', title: 'Scratch 1', code: "<?php\n\n" }];
      state.activeTabId = state.tabs.some((t) => t.id === st.activeTabId) ? st.activeTabId : state.tabs[0].id;
      state.savedSnippets = st.savedSnippets || [];
      state.recentProjects = st.recentProjects || [];
      state.history = st.history || [];
      state.preferences = { ...state.preferences, ...(st.preferences || {}) };
      state.rev = Number(st.rev) || 0;
      const loadedFontSize = Number(state.preferences.fontSize);
      if (!Number.isFinite(loadedFontSize) || loadedFontSize < 12 || loadedFontSize > 22) {
        state.preferences.fontSize = 15;
      } else {
        state.preferences.fontSize = loadedFontSize;
      }

      els.phpBinarySelect.innerHTML = state.phpBinaries.length
        ? state.phpBinaries.map((b) =>
            `<option value="${escapeHtml(b.path)}">PHP ${escapeHtml(b.version)} (${escapeHtml(b.path)})</option>`
          ).join('')
        : '<option value="">System PHP (default)</option>';
      const hasPrefBinary = state.preferences.phpBinary
        && state.phpBinaries.some((b) => b.path === state.preferences.phpBinary);
      if (hasPrefBinary) {
        els.phpBinarySelect.value = state.preferences.phpBinary;
      } else if (state.phpBinaries[0]) {
        state.preferences.phpBinary = state.phpBinaries[0].path;
        els.phpBinarySelect.value = state.phpBinaries[0].path;
      } else {
        state.preferences.phpBinary = '';
        els.phpBinarySelect.value = '';
      }
      phpBinarySelectUI.sync();

      els.dockerWorkdirInput.value = state.preferences.dockerWorkdir || '/var/www/html';

      applyVisualPreferences();
      renderTabs();

      const active = getActiveTab();
      setEditorValue(active ? active.code : "<?php\n\n", true);
      renderEditorOverlay();

      // From here on edits may be persisted; the baseline is what the server
      // already has, so only genuine changes are sent.
      resetSaveBaseline();
      state.loaded = true;

      // Launcher/container defaults are applied exactly once, through the
      // normal save path: GET /api/status stays side-effect free and an
      // explicit playground choice is not overridden on reload.
      const defaults = res.defaults || {};
      if (!st.defaults_seeded && (defaults.projectPath || defaults.dockerContainer)) {
        const hasConfiguredTarget = Boolean(state.preferences.projectPath || state.preferences.dockerContainer);
        if (!hasConfiguredTarget) {
          if (defaults.projectPath) {
            state.preferences.projectPath = defaults.projectPath;
            state.preferences.driver = 'local';
          }
          if (defaults.dockerContainer) {
            state.preferences.dockerContainer = defaults.dockerContainer;
            state.preferences.driver = 'docker';
          }
        }
        state.defaultsSeeded = true;
        scheduleSave();
      }

      await introspectTarget();
    } catch (err) {
      showBootError(err);
    }
  }

  init();
})();
