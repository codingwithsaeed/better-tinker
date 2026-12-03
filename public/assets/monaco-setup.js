(() => {
  'use strict';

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
  }

  function registerThemes(monaco) {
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

  function registerHoverProvider(monaco, getContextFn) {
    return monaco.languages.registerHoverProvider('bt-php', {
      provideHover(model, position) {
        const token = model.getWordAtPosition(position);
        if (!token) return;
        const { introspection, phpSymbols } = getContextFn();
        const word = token.word.toLowerCase();
        const matches = (item) => item.short.toLowerCase() === word;
        const laravelModel = introspection.models?.find(matches);
        const inline = (text) => '`' + text + '`';
        const lines = [];
        if (laravelModel) {
          const { short, fqcn, table, columns = [], relations = [], relation_types = {} } = laravelModel;
          lines.push(`**Model** ${short} · ${inline(fqcn)}`);
          if (table) lines.push(`Table: ${inline(table)}`);
          if (columns.length) lines.push(`Columns: ${columns.slice(0, 12).map(inline).join(', ')}`);
          if (relations.length) {
            const names = relations.map((name) => relation_types[name]
              ? `${inline(name)} (${relation_types[name]})` : inline(name));
            lines.push(`Relations: ${names.join(', ')}`);
          }
        } else {
          const en = introspection.enums?.find(matches);
          if (en) {
            lines.push(`**Enum** ${inline(en.fqcn)}`);
            if (en.cases?.length) lines.push(`Cases: ${en.cases.map((c) => inline(c.name)).join(', ')}`);
          } else {
            const fn = phpSymbols.functions?.find((f) => f.name.toLowerCase() === word);
            if (!fn) return;
            lines.push(['```php', fn.name + fn.sig, '```'].join('\n'));
          }
        }
        return { contents: [{ value: lines.join('\n\n') }] };
      }
    });
  }

  window.BetterTinkerMonaco = { registerBetterPhpLanguage, registerThemes, registerHoverProvider };
})();
