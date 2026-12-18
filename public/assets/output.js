(() => {
  'use strict';

  function structured(value) {
    return ['array', 'collection', 'eloquent_model', 'object'].includes(value?.__type);
  }

  function isList(value) {
    return value.is_list ?? Object.keys(value.items || {}).every((key, i) => key === String(i));
  }

  function record(value) {
    if (value.__type === 'eloquent_model') {
      return { ...value.attributes?.items, ...value.relations?.items };
    }
    return value.__type === 'object' ? value.properties || {} : value.items || {};
  }

  function toPlainValue(value) {
    if (value === null || typeof value !== 'object') return value;
    if (Array.isArray(value)) return value.map(toPlainValue);
    if (value.__type === 'datetime') return value.iso || value.formatted;
    if (value.__type === 'enum') return value.value ?? value.name;
    if (value.__type === 'special_float') return value.value;
    if (value.__type === 'binary') return `binary(${value.length ?? 0} bytes)`;
    if (value.__type === 'resource') return `resource(${value.resource_type || 'unknown'})`;
    if (value.__type === 'circular_ref') return `*circular ${value.class || 'Object'}#${value.object_id ?? '?'}*`;
    if (value.__type === 'array_summary') return `array(${value.count ?? 0}) [max depth]`;
    if (value.__type === 'object_summary') return `${value.class || 'Object'}#${value.object_id ?? '?'} [max depth]`;
    if (value.__type === 'uninitialized') return 'uninitialized';
    if (['array', 'collection'].includes(value.__type) && isList(value)) {
      return Object.values(value.items || {}).map(toPlainValue);
    }
    const fields = structured(value) ? record(value) : value;
    return Object.fromEntries(Object.entries(fields).map(([k, v]) => [k, toPlainValue(v)]));
  }

  function extractTabularData(value) {
    if (!['array', 'collection'].includes(value?.__type) || !isList(value)) return null;
    const columns = new Set();
    const rows = [];
    for (const row of Object.values(value.items || {})) {
      if (row !== null) {
        if (!['eloquent_model', 'object', 'array'].includes(row?.__type)) return null;
        if (row.__type === 'array' && isList(row)) return null;
        Object.keys(record(row)).forEach(key => columns.add(key));
      }
      rows.push(toPlainValue(row));
    }
    return columns.size ? { columns: [...columns], rows } : null;
  }

  function cellText(value) {
    return typeof value === 'object' ? JSON.stringify(value) : String(value);
  }

  function getCell(row, key) {
    return row && Object.hasOwn(row, key) ? row[key] : undefined;
  }

  function formatCsv({ columns, rows }) {
    function field(value) {
      if (value == null) return '';
      const text = cellText(value);
      return /[",\r\n]/.test(text) ? '"' + text.replace(/"/g, '""') + '"' : text;
    }
    return [columns, ...rows.map(row => columns.map(key => getCell(row, key)))]
      .map(row => row.map(field).join(',')).join('\r\n');
  }

  function createRenderer({ els, escapeHtml, shortClass, jumpToEditorLine, showToast }) {
    const noMatches = '<span class="val-null">No matching values</span>';
    let current = null;
    let table = null;
    let view = 'tree';
    let queryFilter = 'all';

    async function copy(text, message) {
      try {
        await navigator.clipboard.writeText(text);
        showToast(message);
      } catch {
        showToast('Could not copy to clipboard');
      }
    }

    els.resultContent.addEventListener('click', event => {
      const button = event.target.closest('button');
      if (!current || !button) return;
      const { jump, view: mode, copy: format } = button.dataset;
      if (jump) jumpToEditorLine(Number(jump));
      if (mode) {
        view = mode;
        drawResult();
        els.resultContent.querySelector(`[data-view="${mode}"]`).focus();
      }
      if (format === 'JSON') copy(JSON.stringify(toPlainValue(current.result), null, 2), 'Copied JSON to clipboard');
      if (format === 'CSV') copy(formatCsv(table), 'Copied CSV to clipboard');
    });
    // Filtering re-renders whole trees: collapse keystroke bursts into one pass.
    const debounce = (fn, wait = 120) => {
      let timer = null;
      return (...args) => {
        clearTimeout(timer);
        timer = setTimeout(() => {
          timer = null;
          fn(...args);
        }, wait);
      };
    };
    els.outputSearchInput.addEventListener('input', debounce(() => { if (current) drawResult(); }));
    els.querySearchInput.addEventListener('input', debounce(renderQueries));
    els.queriesFilterBar.addEventListener('click', event => {
      const button = event.target.closest('[data-filter]');
      if (!button) return;
      queryFilter = button.dataset.filter;
      renderQueries();
    });
    els.queriesContent.addEventListener('click', event => {
      const button = event.target.closest('.btn-copy-sql');
      if (button) copy(button.dataset.sql, 'SQL copied to clipboard');
    });

    function clearOutput(title = 'Output cleared', hint = 'Press Cmd + Enter to evaluate again.') {
      current = table = null;
      queryFilter = 'all';
      els.querySearchInput.value = els.outputSearchInput.value = '';
      els.outputFilterBar.hidden = true;
      els.telemetryBar.style.display = els.badgeQueries.style.display = 'none';
      els.resultContent.innerHTML = `<div class="empty-placeholder"><div class="empty-heading">${escapeHtml(title)}</div><div class="empty-sub">${escapeHtml(hint)}</div></div>`;
      renderQueries();
    }

    function renderTable({ columns, rows }) {
      const headers = columns.map(key => `<th scope="col">${escapeHtml(key)}</th>`).join('');
      const body = rows.map((row, i) => {
        const cells = columns.map(key => {
          const value = getCell(row, key);
          const text = value === undefined ? '' : cellText(value);
          const preview = text.length > 120 ? text.slice(0, 119) + '…' : text;
          return `<td>${escapeHtml(preview)}</td>`;
        }).join('');
        return `<tr><th scope="row">${i + 1}</th>${cells}</tr>`;
      }).join('');
      return `<div class="out-table-wrap"><table class="out-table"><thead><tr><th scope="col">#</th>${headers}</tr></thead><tbody>${body}</tbody></table></div>`;
    }

    function renderOutput(res) {
      current = res;
      table = res.has_result ? extractTabularData(res.result) : null;
      const meta = res.meta || {};
      els.telemetryBar.style.display = 'flex';
      els.telemetryRollback.style.display = meta.tx_rolled_back ? 'inline-block' : 'none';
      els.telemetryStats.textContent = `${meta.exec_ms ?? 0} ms · ${meta.memory_mb ?? 0} MB`;

      const qCount = (res.queries || []).length;
      const dupCount = meta.duplicate_query_count || 0;
      els.badgeQueries.style.display = qCount > 0 ? 'inline-block' : 'none';
      els.badgeQueries.textContent = String(qCount);
      els.badgeQueries.className = `tab-counter ${dupCount > 0 ? 'warn' : ''}`;

      drawResult();
      renderQueries();
    }

    function drawResult() {
      const res = current;
      const meta = res.meta || {};
      const showTable = table && view === 'table';
      const searchable = (res.has_result && structured(res.result) && !showTable) ||
        (res.dumps || []).some(d => structured(d.value));
      els.outputFilterBar.hidden = !searchable;
      const term = searchable ? els.outputSearchInput.value.trim() : '';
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
              <div class="out-mono tree-root">${renderValueTree(d.value, term) || noMatches}</div>
            </div>
          `);
        });
      }

      if (res.has_result && !(res.result === null && (res.stdout || (res.dumps && res.dumps.length)))) {
        blocks.push(`
          <div class="out-block">
            <div class="out-label-row"><span class="out-label">Return Value</span>
              <div class="output-actions">
                ${table ? `<div class="segmented" role="group" aria-label="Result view">${['tree', 'table'].map(mode =>
                  `<button type="button" class="seg-btn ${view === mode ? 'active' : ''}" data-view="${mode}" aria-pressed="${view === mode}">${mode === 'tree' ? 'Tree' : 'Table'}</button>`).join('')}</div>` : ''}
                ${structured(res.result) ? '<button class="btn-ghost-sm" type="button" data-copy="JSON">Copy JSON</button>' : ''}
                ${table ? '<button class="btn-ghost-sm" type="button" data-copy="CSV">Copy CSV</button>' : ''}
              </div>
            </div>
            <div class="out-mono tree-root">${showTable ? renderTable(table) : renderValueTree(res.result, term) || noMatches}</div>
          </div>
        `);
      }

      els.resultContent.innerHTML = blocks.length > 0
        ? blocks.join('')
        : `<div class="empty-placeholder"><div class="empty-heading">Executed (${meta.exec_ms ?? 0} ms)</div><div class="empty-sub">Statement finished with no return value or console output.</div></div>`;
    }

    function renderQueries() {
      const queries = current?.queries || [];
      const meta = current?.meta || {};
      els.queriesFilterBar.hidden = !queries.length;
      const term = els.querySearchInput.value.trim().toLowerCase();
      const filters = {
        all: () => true,
        duplicate: q => q.is_duplicate,
        slow: q => q.time_ms > 50
      };
      for (const button of els.queriesFilterBar.querySelectorAll('[data-filter]')) {
        const filter = button.dataset.filter;
        button.textContent = button.dataset.label + ' (' + queries.filter(filters[filter]).length + ')';
        button.setAttribute('aria-pressed', String(filter === queryFilter));
      }
      if (!queries.length) {
        els.queriesContent.innerHTML = `<div class="empty-placeholder"><div class="empty-heading">No SQL queries recorded</div><div class="empty-sub">Eloquent and DB queries will appear here with execution times.</div></div>`;
        return;
      }

      const warn = (meta.duplicate_query_count || 0) > 0
        ? `<div class="warn-strip">Potential N+1 detected: ${meta.duplicate_query_count} repeated queries (${meta.query_total_ms ?? 0} ms total)</div>`
        : '';

      const cards = queries.map((q, i) => {
        if (!filters[queryFilter](q) || ![q.sql, q.interpolated_sql].some(sql => sql?.toLowerCase().includes(term))) return '';
        return `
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
      `;
      }).join('');
      els.queriesContent.innerHTML = warn + (cards || '<div class="empty-placeholder">No matching queries</div>');
    }

    function renderValueTree(root, term) {
      const pattern = term && new RegExp('(' + term.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + ')', 'i');
      function matches(text) {
        return !pattern || pattern.test(text);
      }
      function span(css, text) {
        const html = pattern
          ? String(text).split(pattern).map((part, i) => i % 2
            ? `<mark class="tree-match">${escapeHtml(part)}</mark>` : escapeHtml(part)).join('')
          : escapeHtml(text);
        return `<span class="${css}">${html}</span>`;
      }

      function node(value, depth, keep) {
        if (!structured(value)) {
          let tokens;
          if (value?.__type === 'datetime') {
            tokens = [['class', shortClass(value.class)], ['string', value.formatted], ['meta', value.timezone || '']];
          } else if (value?.__type === 'enum') {
            tokens = [['class', value.class + '::' + value.name]];
            if (value.value != null) tokens.push(['number', '= ' + JSON.stringify(value.value)]);
          } else if (value?.__type === 'special_float') {
            tokens = [['number', String(value.value)]];
          } else if (value?.__type === 'binary') {
            tokens = [['meta', `binary(${value.length ?? 0} bytes)`]];
            if (value.base64) {
              const preview = value.base64.length > 48 ? value.base64.slice(0, 48) + '…' : value.base64;
              tokens.push(['string', 'base64:' + preview]);
            }
          } else if (value?.__type === 'resource') {
            tokens = [['meta', `resource(${value.resource_type || 'unknown'})`]];
          } else if (value?.__type === 'circular_ref') {
            tokens = [['meta', `*circular ${shortClass(value.class)}#${value.object_id ?? '?'}*`]];
          } else if (value?.__type === 'array_summary') {
            tokens = [['meta', `array(${value.count ?? 0}) [max depth]`]];
          } else if (value?.__type === 'object_summary') {
            tokens = [['class', shortClass(value.class)], ['meta', `#${value.object_id ?? '?'} [max depth]`]];
          } else if (value?.__type === 'uninitialized') {
            tokens = [['null', 'uninitialized']];
          } else {
            const css = value === null ? 'null' : typeof value === 'boolean' ? 'bool' : typeof value;
            tokens = [[css, JSON.stringify(value)]];
          }
          if (!keep && !tokens.some(([, text]) => matches(text))) return '';
          return tokens.map(([css, text]) => span('val-' + css, text)).join(' ');
        }

        const type = value.__type;
        const sequence = type === 'array' || type === 'collection';
        const fields = Object.entries(record(value));
        const hasExactCount = value.count !== null && value.count !== undefined;
        const count = hasExactCount ? value.count : fields.length;
        const label = type === 'array' ? `array(${count})` :
          type === 'collection' ? shortClass(value.class) : value.class;
        const meta = type === 'collection'
          ? (hasExactCount ? `(${count} items)` : `(${fields.length}+ items)`)
          : (type === 'eloquent_model' ? `#${value.key ?? 'new'} · ${value.table || ''}` : value.string_preview || '');
        const keepChildren = keep || matches(label) || (meta && matches(meta));
        const children = fields.map(([key, child]) => {
          const content = node(child, depth + 1, keepChildren || matches(key));
          if (!content) return '';
          const relation = type === 'eloquent_model' && Object.hasOwn(value.relations?.items || {}, key);
          return `<div>${span(relation ? 'val-class' : 'val-key', key)}${sequence ? ' => ' : ': '}${content}</div>`;
        }).join('');
        if (!keepChildren && !children) return '';
        const summary = span(type === 'array' ? 'val-meta' : 'val-class', label) + (meta ? ' ' + span('val-meta', meta) : '');
        if (!fields.length) return summary + ' ' + span('val-null', sequence ? '[]' : '{}');
        const moreText = hasExactCount ? `… ${Math.max(0, count - fields.length)} more` : '… more items';
        const more = value.truncated && keepChildren ? span('val-null', moreText) : '';
        return `<details ${depth === 0 || term ? 'open' : ''}><summary class="tree-summary"><span class="tree-caret">▶</span> ${summary}</summary><div class="tree-node">${children}${more}</div></details>`;
      }
      return node(root, 0, !term);
    }

    return { renderOutput, clearOutput };
  }

  window.BetterTinkerOutput = { createRenderer, toPlainValue, extractTabularData, formatCsv };
})();
