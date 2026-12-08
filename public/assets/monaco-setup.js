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
        { token: 'metatag.php', foreground: 'ef596f', fontStyle: 'bold' },
        { token: 'keyword', foreground: 'd55fde' },
        { token: 'variable', foreground: 'ef596f' },
        { token: 'string', foreground: '89ca78' },
        { token: 'string.escape', foreground: '2bbac5', fontStyle: 'bold' },
        { token: 'number', foreground: 'd19a66' },
        { token: 'number.hex', foreground: 'd19a66' },
        { token: 'number.binary', foreground: 'd19a66' },
        { token: 'type', foreground: 'e5c07b' },
        { token: 'entity.name.function', foreground: '61afef' },
        { token: 'comment', foreground: '747d8c', fontStyle: 'italic' },
        { token: 'comment.magic', foreground: '2bbac5', fontStyle: 'bold' },
        { token: 'annotation', foreground: 'e5c07b' },
        { token: 'operator', foreground: '2bbac5' },
        { token: 'delimiter.bracket', foreground: 'e5c07b' }
      ],
      colors: {
        'editor.background': '#0b0d11',
        'editor.foreground': '#f3f6fa',
        'editor.lineHighlightBackground': '#141821',
        'editor.lineHighlightBorder': '#00000000',
        'editorLineNumber.foreground': '#525a68',
        'editorLineNumber.activeForeground': '#f3f6fa',
        'editorGutter.background': '#08090d',
        'editorCursor.foreground': '#61afef',
        'editor.selectionBackground': '#61afef4d',
        'editor.inactiveSelectionBackground': '#61afef26',
        'editorBracketMatch.background': '#61afef33',
        'editorBracketMatch.border': '#61afefbb',
        'editorWidget.background': '#11141a',
        'editorWidget.border': '#333a48',
        'input.background': '#08090d',
        'input.border': '#333a48'
      }
    });

    monaco.editor.defineTheme('bt-light', {
      base: 'vs',
      inherit: true,
      rules: [
        { token: 'metatag.php', foreground: 'e45649', fontStyle: 'bold' },
        { token: 'keyword', foreground: 'a626a4' },
        { token: 'variable', foreground: 'e45649' },
        { token: 'string', foreground: '50a14f' },
        { token: 'string.escape', foreground: '0184bc', fontStyle: 'bold' },
        { token: 'number', foreground: '986801' },
        { token: 'type', foreground: 'c18401' },
        { token: 'entity.name.function', foreground: '4078f2' },
        { token: 'comment', foreground: '696c77', fontStyle: 'italic' },
        { token: 'comment.magic', foreground: '0184bc', fontStyle: 'bold' },
        { token: 'annotation', foreground: 'c18401' },
        { token: 'operator', foreground: '0184bc' },
        { token: 'delimiter.bracket', foreground: 'c18401' }
      ],
      colors: {
        'editor.background': '#fdfdfe',
        'editor.foreground': '#1d2129',
        'editor.lineHighlightBackground': '#eceef2',
        'editor.lineHighlightBorder': '#00000000',
        'editorLineNumber.foreground': '#7c8492',
        'editorLineNumber.activeForeground': '#1d2129',
        'editorGutter.background': '#f2f4f7',
        'editorCursor.foreground': '#4078f2',
        'editor.selectionBackground': '#4078f233',
        'editorBracketMatch.background': '#4078f224',
        'editorBracketMatch.border': '#4078f288',
        'editorWidget.background': '#ffffff',
        'editorWidget.border': '#b6bcc9'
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
