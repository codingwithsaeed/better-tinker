<?php

declare(strict_types=1);

namespace BetterTinker\Engine;

final class CodeTransformer
{
    /**
     * @var array<int, bool>
     */
    private const NON_EXPRESSION_STARTERS = [
        T_RETURN => true,
        T_ECHO => true,
        T_THROW => true,
        T_IF => true,
        T_SWITCH => true,
        T_FOR => true,
        T_FOREACH => true,
        T_WHILE => true,
        T_DO => true,
        T_TRY => true,
        T_FUNCTION => true,
        T_CLASS => true,
        T_INTERFACE => true,
        T_TRAIT => true,
        T_ENUM => true,
        T_GLOBAL => true,
        T_STATIC => true,
        T_UNSET => true,
        T_DECLARE => true,
        T_NAMESPACE => true,
        T_USE => true,
        T_GOTO => true,
        T_BREAK => true,
        T_CONTINUE => true,
    ];

    /**
     * @return array{preamble: string, body: string, magicLines: array<int>, isEmpty: bool, hasReturn: bool}
     */
    public function transform(string $rawCode, bool $enableMagic = true): array
    {
        $code = str_replace(["\r\n", "\r"], "\n", $rawCode);

        if (trim($code) === '') {
            return [
                'preamble' => '',
                'body' => '',
                'magicLines' => [],
                'isEmpty' => true,
                'hasReturn' => false,
            ];
        }

        $trimmedLeft = ltrim($code);
        if (str_starts_with($trimmedLeft, '<?=')) {
            $pos = strpos($code, '<?=');
            $sourceForTokens = substr($code, 0, (int) $pos) . '<?php ' . substr($code, (int) $pos + 3);
        } elseif (str_starts_with($trimmedLeft, '<?php')) {
            $sourceForTokens = $code;
        } elseif (str_starts_with($trimmedLeft, '<?')) {
            $pos = strpos($code, '<?');
            $sourceForTokens = substr($code, 0, (int) $pos) . '<?php ' . substr($code, (int) $pos + 2);
        } else {
            $sourceForTokens = '<?php ' . $code;
        }

        $tokens = @token_get_all($sourceForTokens);
        $count = count($tokens);

        $norm = [];
        $currentLine = 1;
        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];
            if (is_array($tok)) {
                $id = $tok[0];
                $text = $tok[1];
                $startLine = $tok[2];
                $endLine = $startLine + substr_count($text, "\n");
                $currentLine = $endLine;
                $norm[] = [
                    'id' => $id,
                    'text' => $text,
                    'line' => $startLine,
                    'endLine' => $endLine,
                ];
            } else {
                $endLine = $currentLine + substr_count($tok, "\n");
                $norm[] = [
                    'id' => null,
                    'text' => $tok,
                    'line' => $currentLine,
                    'endLine' => $endLine,
                ];
                $currentLine = $endLine;
            }
        }

        // Strip leading T_INLINE_HTML whitespace + T_OPEN_TAG while preserving line numbers
        $openIdx = 0;
        if (isset($norm[0]) && $norm[0]['id'] === T_INLINE_HTML && trim($norm[0]['text']) === '') {
            $norm[0]['text'] = str_repeat("\n", substr_count($norm[0]['text'], "\n"));
            $norm[0]['id'] = T_WHITESPACE;
            $openIdx = 1;
        }
        if (isset($norm[$openIdx]) && $norm[$openIdx]['id'] === T_OPEN_TAG) {
            $openText = $norm[$openIdx]['text'];
            $newlines = str_repeat("\n", substr_count($openText, "\n"));
            $norm[$openIdx]['text'] = $newlines;
            $norm[$openIdx]['id'] = T_WHITESPACE;
        }

        $lastSigIdx = $this->findLastSignificantIndex($norm);
        if ($lastSigIdx === null) {
            return [
                'preamble' => '',
                'body' => '',
                'magicLines' => [],
                'isEmpty' => true,
                'hasReturn' => false,
            ];
        }

        $lastTok = $norm[$lastSigIdx];
        $needsTrailingSemicolon = !in_array($lastTok['text'], [';', '}', ':', '{'], true) && $lastTok['id'] !== T_CLOSE_TAG;
        // Also handle trailing `match (...) { ... }` expression without semicolon
        if (!$needsTrailingSemicolon && $lastTok['text'] === '}') {
            $needsTrailingSemicolon = $this->isTrailingMatchExpression($norm, $lastSigIdx);
        }
        if ($needsTrailingSemicolon) {
            array_splice($norm, $lastSigIdx + 1, 0, [[
                'id' => null,
                'text' => ';',
                'line' => $lastTok['endLine'],
                'endLine' => $lastTok['endLine'],
            ]]);
        }

        $nCount = count($norm);
        $braceDepth = 0;
        $parenDepth = 0;
        $bracketDepth = 0;

        /** @var array<int, int|null> $stmtStartByBrace */
        $stmtStartByBrace = [0 => null];

        /** @var array<int, array{start: int, end: int, brace: int, firstSig: int, endLine: int, magicCommentIdx: int|null}> $statements */
        $statements = [];

        for ($i = 0; $i < $nCount; $i++) {
            $tok = $norm[$i];
            $id = $tok['id'];
            $txt = $tok['text'];

            if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT || $id === T_CLOSE_TAG) {
                continue;
            }

            if (($stmtStartByBrace[$braceDepth] ?? null) === null && $txt !== '}' && $txt !== ';') {
                $stmtStartByBrace[$braceDepth] = $i;
            }

            if ($txt === '(') {
                $parenDepth++;
                continue;
            }
            if ($txt === ')') {
                $parenDepth = max(0, $parenDepth - 1);
                continue;
            }
            if ($txt === '[') {
                $bracketDepth++;
                continue;
            }
            if ($txt === ']') {
                $bracketDepth = max(0, $bracketDepth - 1);
                continue;
            }

            if ($txt === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $braceDepth++;
                $stmtStartByBrace[$braceDepth] = null;
                continue;
            }

            if ($txt === '}') {
                unset($stmtStartByBrace[$braceDepth]);
                $braceDepth = max(0, $braceDepth - 1);
                if ($parenDepth === 0 && $bracketDepth === 0) {
                    $start = $stmtStartByBrace[$braceDepth] ?? null;
                    if ($start !== null) {
                        $nextSig = $this->findNextSignificantIndex($norm, $i + 1);
                        $nextId = $nextSig !== null ? $norm[$nextSig]['id'] : null;
                        $firstId = $norm[$start]['id'];

                        $continuesControl = in_array($nextId, [T_ELSE, T_ELSEIF, T_CATCH, T_FINALLY], true)
                            || ($firstId === T_DO && $nextId === T_WHILE);

                        $terminatesBlockStmt = in_array($firstId, [
                            T_IF, T_SWITCH, T_FOR, T_FOREACH, T_WHILE, T_TRY,
                            T_FUNCTION, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_NAMESPACE, T_DECLARE,
                        ], true);

                        if ($terminatesBlockStmt && !$continuesControl) {
                            $statements[] = [
                                'start' => $start,
                                'end' => $i,
                                'brace' => $braceDepth,
                                'firstSig' => $start,
                                'endLine' => $tok['endLine'],
                                'magicCommentIdx' => null,
                            ];
                            $stmtStartByBrace[$braceDepth] = null;
                        }
                    }
                }
                continue;
            }

            if ($txt === ';' && $parenDepth === 0 && $bracketDepth === 0) {
                $start = $stmtStartByBrace[$braceDepth] ?? null;
                if ($start !== null) {
                    $magicIdx = $enableMagic ? $this->findAdjacentMagicComment($norm, $i, $tok['endLine']) : null;
                    $statements[] = [
                        'start' => $start,
                        'end' => $i,
                        'brace' => $braceDepth,
                        'firstSig' => $start,
                        'endLine' => $tok['endLine'],
                        'magicCommentIdx' => $magicIdx,
                    ];
                    $stmtStartByBrace[$braceDepth] = null;
                }
            }
        }

        $preambleParts = [];
        $magicLines = [];

        $lastTopExecStmtKey = null;
        foreach ($statements as $sKey => $stmt) {
            if ($stmt['brace'] !== 0) {
                continue;
            }
            $firstId = $norm[$stmt['firstSig']]['id'];
            if (in_array($firstId, [T_DECLARE, T_NAMESPACE, T_USE], true)) {
                continue;
            }
            $lastTopExecStmtKey = $sKey;
        }

        if ($lastTopExecStmtKey === null) {
            return [
                'preamble' => '',
                'body' => '',
                'magicLines' => [],
                'isEmpty' => true,
                'hasReturn' => false,
            ];
        }

        $prefixAt = [];
        $replaceRange = [];
        $hasReturn = false;

        foreach ($statements as $sKey => $stmt) {
            $start = $stmt['start'];
            $end = $stmt['end'];
            $firstId = $norm[$stmt['firstSig']]['id'];
            $endsWithSemicolon = ($norm[$end]['text'] === ';');

            if ($stmt['brace'] === 0 && in_array($firstId, [T_DECLARE, T_NAMESPACE, T_USE], true) && $endsWithSemicolon) {
                $rawStmt = '';
                $newlines = '';
                for ($k = $start; $k <= $end; $k++) {
                    $rawStmt .= $norm[$k]['text'];
                    $newlines .= str_repeat("\n", substr_count($norm[$k]['text'], "\n"));
                }
                $preambleParts[] = trim($rawStmt);
                $replaceRange[] = [
                    'start' => $start,
                    'end' => $end,
                    'replacement' => $newlines,
                ];
                continue;
            }

            if ($stmt['brace'] === 0 && $firstId === T_RETURN) {
                $hasReturn = true;
            }

            $isLastTop = ($sKey === $lastTopExecStmtKey);
            $hasMagic = ($stmt['magicCommentIdx'] !== null) && $endsWithSemicolon;

            $isExpression = $endsWithSemicolon && !isset(self::NON_EXPRESSION_STARTERS[$firstId]);
            if ($firstId === T_STATIC) {
                $nextSig = $this->findNextSignificantIndex($norm, $stmt['firstSig'] + 1);
                if ($nextSig !== null && $norm[$nextSig]['id'] === T_DOUBLE_COLON) {
                    $isExpression = $endsWithSemicolon;
                }
            }

            if ($hasMagic) {
                $line = $stmt['endLine'];
                $magicLines[] = $line;

                if ($firstId === T_RETURN) {
                    $exprStart = $this->findNextSignificantIndex($norm, $stmt['firstSig'] + 1);
                    if ($exprStart !== null && $exprStart < $end) {
                        $prefixAt[$exprStart] = ($prefixAt[$exprStart] ?? '') . sprintf('$__bt_record_magic(%d, (', $line);
                        $prefixAt[$end] = '))' . ($prefixAt[$end] ?? '');
                    }
                } elseif ($isExpression) {
                    if ($isLastTop) {
                        $hasReturn = true;
                    }
                    $prefix = ($isLastTop ? 'return ' : '') . sprintf('$__bt_record_magic(%d, (', $line);
                    $prefixAt[$start] = ($prefixAt[$start] ?? '') . $prefix;
                    $prefixAt[$end] = '))' . ($prefixAt[$end] ?? '');
                }
            } elseif ($isLastTop && $isExpression) {
                $hasReturn = true;
                $prefixAt[$start] = 'return ' . ($prefixAt[$start] ?? '');
            }
        }

        foreach ($replaceRange as $rep) {
            $norm[$rep['start']]['text'] = $rep['replacement'];
            for ($k = $rep['start'] + 1; $k <= $rep['end']; $k++) {
                $norm[$k]['text'] = '';
            }
        }

        $body = '';
        for ($i = 0; $i < $nCount; $i++) {
            if (isset($prefixAt[$i])) {
                $body .= $prefixAt[$i];
            }
            $body .= $norm[$i]['text'];
        }

        return [
            'preamble' => implode("\n", $preambleParts),
            'body' => $body,
            'magicLines' => array_values(array_unique($magicLines)),
            'isEmpty' => false,
            'hasReturn' => $hasReturn,
        ];
    }

    /**
     * @param array<int, array{id: int|null, text: string, line: int, endLine: int}> $norm
     */
    private function findLastSignificantIndex(array $norm): ?int
    {
        for ($i = count($norm) - 1; $i >= 0; $i--) {
            $id = $norm[$i]['id'];
            if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT || $id === T_OPEN_TAG || $id === T_CLOSE_TAG) {
                continue;
            }
            if ($norm[$i]['text'] === '') {
                continue;
            }
            return $i;
        }

        return null;
    }

    /**
     * @param array<int, array{id: int|null, text: string, line: int, endLine: int}> $norm
     */
    private function findNextSignificantIndex(array $norm, int $from): ?int
    {
        $count = count($norm);
        for ($i = $from; $i < $count; $i++) {
            $id = $norm[$i]['id'];
            if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT) {
                continue;
            }
            return $i;
        }

        return null;
    }

    /**
     * @param array<int, array{id: int|null, text: string, line: int, endLine: int}> $norm
     */
    private function findAdjacentMagicComment(array $norm, int $semicolonIdx, int $line): ?int
    {
        $count = count($norm);
        for ($i = $semicolonIdx + 1; $i < $count; $i++) {
            $tok = $norm[$i];
            if ($tok['line'] > $line) {
                return null;
            }
            if ($tok['id'] === T_WHITESPACE) {
                if (str_contains($tok['text'], "\n")) {
                    return null;
                }
                continue;
            }
            if ($tok['id'] === T_COMMENT) {
                $trimmed = trim($tok['text']);
                if (preg_match('/^(\/\/\s*\?|#\s*\?|\/\*\s*\?\s*\*\/)/', $trimmed) === 1) {
                    return $i;
                }
            }
            return null;
        }

        return null;
    }

    /**
     * Check if a trailing `}` closes a `match (...) { ... }` expression at top level.
     *
     * @param array<int, array{id: int|null, text: string, line: int, endLine: int}> $norm
     */
    private function isTrailingMatchExpression(array $norm, int $closeBraceIdx): bool
    {
        $depth = 0;
        $openBraceIdx = null;
        for ($i = $closeBraceIdx; $i >= 0; $i--) {
            $txt = $norm[$i]['text'];
            $id = $norm[$i]['id'];
            if ($txt === '}') {
                $depth++;
            } elseif ($txt === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth--;
                if ($depth === 0) {
                    $openBraceIdx = $i;
                    break;
                }
            }
        }
        if ($openBraceIdx === null) {
            return false;
        }

        // Walk backwards past `(...)` before `{`
        $pDepth = 0;
        for ($i = $openBraceIdx - 1; $i >= 0; $i--) {
            $id = $norm[$i]['id'];
            $txt = $norm[$i]['text'];
            if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT) {
                continue;
            }
            if ($txt === ')') {
                $pDepth++;
                continue;
            }
            if ($txt === '(') {
                $pDepth--;
                if ($pDepth === 0) {
                    // Find token immediately preceding `(`
                    for ($j = $i - 1; $j >= 0; $j--) {
                        $jid = $norm[$j]['id'];
                        if ($jid === T_WHITESPACE || $jid === T_COMMENT || $jid === T_DOC_COMMENT) {
                            continue;
                        }
                        return $jid === T_MATCH;
                    }
                    return false;
                }
                continue;
            }
            if ($pDepth === 0) {
                return false;
            }
        }

        return false;
    }
}
