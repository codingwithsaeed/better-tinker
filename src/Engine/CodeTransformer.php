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
        T_ABSTRACT => true,
        T_FINAL => true,
        T_CONST => true,
        T_PUBLIC => true,
        T_PROTECTED => true,
        T_PRIVATE => true,
        T_VAR => true,
        T_CASE => true,
        T_DEFAULT => true,
        T_ENDIF => true,
        T_ENDFOR => true,
        T_ENDFOREACH => true,
        T_ENDWHILE => true,
        T_ENDSWITCH => true,
        T_ENDDECLARE => true,
        T_HALT_COMPILER => true,
        T_READONLY => true,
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
        } elseif (stripos($trimmedLeft, '<?php') === 0) {
            $pos = stripos($code, '<?php');
            $sourceForTokens = substr($code, 0, (int) $pos) . '<?php' . substr($code, (int) $pos + 5);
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

        // Strip trailing close tag (and trailing whitespace-only inline HTML) while preserving newlines
        for ($i = count($norm) - 1; $i >= 0; $i--) {
            $id = $norm[$i]['id'];
            if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT) {
                continue;
            }
            if ($id === T_INLINE_HTML && trim($norm[$i]['text']) === '') {
                $norm[$i]['text'] = str_repeat("\n", substr_count($norm[$i]['text'], "\n"));
                $norm[$i]['id'] = T_WHITESPACE;
                continue;
            }
            if ($id === T_CLOSE_TAG) {
                $norm[$i]['text'] = str_repeat("\n", substr_count($norm[$i]['text'], "\n"));
                $norm[$i]['id'] = T_WHITESPACE;
                continue;
            }
            break;
        }

        $preambleParts = [];
        $this->unwrapBracedNamespaces($norm, $preambleParts);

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

        // Check whether the user ended outside PHP mode (e.g. close tag + inline HTML)
        $inPhpMode = true;
        for ($i = 0, $tc = count($norm); $i < $tc; $i++) {
            $tid = $norm[$i]['id'];
            if ($tid === T_CLOSE_TAG) {
                $inPhpMode = false;
            } elseif ($tid === T_OPEN_TAG || $tid === T_OPEN_TAG_WITH_ECHO) {
                $inPhpMode = true;
            }
        }

        $lastTok = $norm[$lastSigIdx];
        $needsTrailingSemicolon = $inPhpMode
            && !in_array($lastTok['text'], [';', '}', ':', '{'], true)
            && !in_array($lastTok['id'], [T_CLOSE_TAG, T_INLINE_HTML], true);
        // Also handle trailing `match (...) { ... }` expression without semicolon
        if (!$needsTrailingSemicolon && $inPhpMode && $lastTok['text'] === '}') {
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
        $altControlDepth = 0;
        $parenDepthByBrace = [0 => 0];
        $bracketDepthByBrace = [0 => 0];

        /** @var array<int, int|null> $stmtStartByBrace */
        $stmtStartByBrace = [0 => null];

        /** @var array<int, array{start: int, end: int, brace: int, effectiveBrace: int, firstSig: int, endLine: int, magicCommentIdx: int|null}> $statements */
        $statements = [];

        for ($i = 0; $i < $nCount; $i++) {
            $tok = $norm[$i];
            $id = $tok['id'];
            $txt = $tok['text'];

            if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT || $id === T_CLOSE_TAG || $id === T_OPEN_TAG || $id === T_INLINE_HTML) {
                continue;
            }

            if (($stmtStartByBrace[$braceDepth] ?? null) === null && $txt !== '}' && $txt !== ';') {
                $stmtStartByBrace[$braceDepth] = $i;
            }

            if ($txt === '(') {
                $parenDepthByBrace[$braceDepth]++;
                continue;
            }
            if ($txt === ')') {
                $parenDepthByBrace[$braceDepth] = max(0, $parenDepthByBrace[$braceDepth] - 1);
                continue;
            }
            if ($txt === '[' || $id === T_ATTRIBUTE) {
                $bracketDepthByBrace[$braceDepth]++;
                continue;
            }
            if ($txt === ']') {
                $bracketDepthByBrace[$braceDepth] = max(0, $bracketDepthByBrace[$braceDepth] - 1);
                continue;
            }

            if ($txt === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $braceDepth++;
                $stmtStartByBrace[$braceDepth] = null;
                $parenDepthByBrace[$braceDepth] = 0;
                $bracketDepthByBrace[$braceDepth] = 0;
                continue;
            }

            if ($txt === '}') {
                unset($stmtStartByBrace[$braceDepth], $parenDepthByBrace[$braceDepth], $bracketDepthByBrace[$braceDepth]);
                $braceDepth = max(0, $braceDepth - 1);
                if ($parenDepthByBrace[$braceDepth] === 0 && $bracketDepthByBrace[$braceDepth] === 0) {
                    $start = $stmtStartByBrace[$braceDepth] ?? null;
                    if ($start !== null) {
                        $nextSig = $this->findNextSignificantIndex($norm, $i + 1);
                        $nextId = $nextSig !== null ? $norm[$nextSig]['id'] : null;
                        $effFirstId = $norm[$this->effectiveStarterIndex($norm, $start, $i)]['id'];

                        $continuesControl = in_array($nextId, [T_ELSE, T_ELSEIF, T_CATCH, T_FINALLY], true)
                            || ($effFirstId === T_DO && $nextId === T_WHILE);

                        $terminatesBlockStmt = in_array($effFirstId, [
                            T_IF, T_SWITCH, T_FOR, T_FOREACH, T_WHILE, T_TRY,
                            T_FUNCTION, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_NAMESPACE, T_DECLARE,
                        ], true);

                        if ($terminatesBlockStmt && !$continuesControl) {
                            $statements[] = [
                                'start' => $start,
                                'end' => $i,
                                'brace' => $braceDepth,
                                'effectiveBrace' => $braceDepth + $altControlDepth,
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

            if ($txt === ':' && $parenDepthByBrace[$braceDepth] === 0 && $bracketDepthByBrace[$braceDepth] === 0) {
                $start = $stmtStartByBrace[$braceDepth] ?? null;
                if ($start !== null) {
                    $startId = $norm[$start]['id'];
                    $opensAltControl = in_array($startId, [T_IF, T_FOR, T_FOREACH, T_WHILE, T_SWITCH, T_DECLARE], true);
                    $isControlOrCaseColon = $opensAltControl || in_array($startId, [T_ELSE, T_ELSEIF, T_CASE, T_DEFAULT], true);
                    $isGotoLabel = ($startId === T_STRING && $this->findNextSignificantIndex($norm, $start + 1) === $i);
                    if ($isControlOrCaseColon || $isGotoLabel) {
                        if ($opensAltControl) {
                            $altControlDepth++;
                        }
                        $stmtStartByBrace[$braceDepth] = null;
                    }
                }
                continue;
            }

            if ($txt === ';' && $parenDepthByBrace[$braceDepth] === 0 && $bracketDepthByBrace[$braceDepth] === 0) {
                $start = $stmtStartByBrace[$braceDepth] ?? null;
                if ($start !== null) {
                    $startId = $norm[$start]['id'];
                    if (in_array($startId, [T_ENDIF, T_ENDFOR, T_ENDFOREACH, T_ENDWHILE, T_ENDSWITCH, T_ENDDECLARE], true)) {
                        $altControlDepth = max(0, $altControlDepth - 1);
                    }
                    $magicIdx = $enableMagic ? $this->findAdjacentMagicComment($norm, $i, $tok['endLine']) : null;
                    $statements[] = [
                        'start' => $start,
                        'end' => $i,
                        'brace' => $braceDepth,
                        'effectiveBrace' => $braceDepth + $altControlDepth,
                        'firstSig' => $start,
                        'endLine' => $tok['endLine'],
                        'magicCommentIdx' => $magicIdx,
                    ];
                    $stmtStartByBrace[$braceDepth] = null;
                }
            }
        }

        $magicLines = [];

        $lastTopExecStmtKey = null;
        foreach ($statements as $sKey => $stmt) {
            if ($stmt['effectiveBrace'] !== 0) {
                continue;
            }
            if ($this->isPreambleStatement($norm, $stmt['start'], $stmt['end'])) {
                continue;
            }
            $lastTopExecStmtKey = $sKey;
        }

        if ($lastTopExecStmtKey === null && !$inPhpMode) {
            // HTML-only snippet after close tag: emit a no-op closure body that re-opens PHP.
            return [
                'preamble' => implode("\n", $preambleParts),
                'body' => implode('', array_column($norm, 'text')) . "\n<?php",
                'magicLines' => [],
                'isEmpty' => false,
                'hasReturn' => false,
            ];
        }

        if ($lastTopExecStmtKey === null) {
            return [
                'preamble' => implode("\n", $preambleParts),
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
            $effFirstIdx = $this->effectiveStarterIndex($norm, $start, $end);
            $firstId = $norm[$effFirstIdx]['id'];
            $endsWithSemicolon = ($norm[$end]['text'] === ';');

            if ($stmt['effectiveBrace'] === 0 && $endsWithSemicolon && $this->isPreambleStatement($norm, $start, $end)) {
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

            if ($stmt['effectiveBrace'] === 0 && $firstId === T_RETURN) {
                $hasReturn = true;
            }

            $isLastTop = ($sKey === $lastTopExecStmtKey);
            $hasMagic = ($stmt['magicCommentIdx'] !== null) && $endsWithSemicolon;

            $isExpression = $endsWithSemicolon
                && !isset(self::NON_EXPRESSION_STARTERS[$firstId])
                && $norm[$start]['id'] !== T_ATTRIBUTE;
            if ($firstId === T_STATIC) {
                $nextSig = $this->findNextSignificantIndex($norm, $effFirstIdx + 1);
                if ($nextSig !== null && $norm[$nextSig]['id'] === T_DOUBLE_COLON) {
                    $isExpression = $endsWithSemicolon;
                }
            }

            if ($hasMagic) {
                $line = $stmt['endLine'];
                $magicLines[] = $line;

                if ($firstId === T_RETURN) {
                    $exprStart = $this->findNextSignificantIndex($norm, $effFirstIdx + 1);
                    if ($exprStart !== null && $exprStart < $end) {
                        $prefixAt[$exprStart] = ($prefixAt[$exprStart] ?? '') . sprintf('($GLOBALS[\'__bt_record_magic\'])(%d, (', $line);
                        $prefixAt[$end] = '))' . ($prefixAt[$end] ?? '');
                    }
                } elseif ($isExpression) {
                    if ($isLastTop) {
                        $hasReturn = true;
                    }
                    $prefix = ($isLastTop ? 'return ' : '') . sprintf('($GLOBALS[\'__bt_record_magic\'])(%d, (', $line);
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
        if (!$inPhpMode) {
            $body .= "\n<?php";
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
     * Unwrap single top-level braced `namespace Foo { ... }` or `namespace { ... }`
     * blocks into a preamble declaration while preserving original line numbers.
     *
     * @param array<int, array{id: int|null, text: string, line: int, endLine: int}> $norm
     * @param array<int, string> $preambleParts
     */
    private function unwrapBracedNamespaces(array &$norm, array &$preambleParts): void
    {
        $count = count($norm);
        $depth = 0;
        for ($i = 0; $i < $count; $i++) {
            $id = $norm[$i]['id'];
            $txt = $norm[$i]['text'];
            if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT) {
                continue;
            }
            if ($txt === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
                continue;
            }
            if ($txt === '}') {
                $depth = max(0, $depth - 1);
                continue;
            }
            if ($depth !== 0 || $id !== T_NAMESPACE) {
                continue;
            }

            $nextSig = $this->findNextSignificantIndex($norm, $i + 1);
            if ($nextSig !== null && $norm[$nextSig]['id'] === T_NS_SEPARATOR) {
                continue;
            }

            // Look ahead for ';' vs '{'
            $openIdx = null;
            $nameParts = '';
            for ($k = $i + 1; $k < $count; $k++) {
                $kt = $norm[$k]['text'];
                $kid = $norm[$k]['id'];
                if ($kt === ';') {
                    break;
                }
                if ($kt === '{') {
                    $openIdx = $k;
                    break;
                }
                if ($kid !== T_COMMENT && $kid !== T_DOC_COMMENT) {
                    $nameParts .= $kt;
                }
            }
            if ($openIdx === null) {
                continue;
            }

            // Find matching '}'
            $bDepth = 0;
            $closeIdx = null;
            for ($k = $openIdx; $k < $count; $k++) {
                $kt = $norm[$k]['text'];
                $kid = $norm[$k]['id'];
                if ($kt === '{' || $kid === T_CURLY_OPEN || $kid === T_DOLLAR_OPEN_CURLY_BRACES) {
                    $bDepth++;
                } elseif ($kt === '}') {
                    $bDepth--;
                    if ($bDepth === 0) {
                        $closeIdx = $k;
                        break;
                    }
                }
            }
            if ($closeIdx === null) {
                continue;
            }

            $nsName = trim($nameParts);
            if ($nsName !== '') {
                $preambleParts[] = 'namespace ' . $nsName . ';';
            }

            for ($k = $i; $k <= $openIdx; $k++) {
                $norm[$k]['text'] = str_repeat("\n", substr_count($norm[$k]['text'], "\n"));
                $norm[$k]['id'] = T_WHITESPACE;
            }
            $norm[$closeIdx]['text'] = str_repeat("\n", substr_count($norm[$closeIdx]['text'], "\n"));
            $norm[$closeIdx]['id'] = T_WHITESPACE;
            break;
        }
    }

    /**
     * Advance past leading attributes `#[...]` and class/fn modifiers (`final`,
     * `abstract`, `readonly`) to inspect the true construct starter token.
     *
     * @param array<int, array{id: int|null, text: string, line: int, endLine: int}> $norm
     */
    private function effectiveStarterIndex(array $norm, int $start, int $end): int
    {
        $attrDepth = 0;
        for ($i = $start; $i <= $end; $i++) {
            $id = $norm[$i]['id'];
            $txt = $norm[$i]['text'];
            if ($id === T_ATTRIBUTE) {
                $attrDepth++;
                continue;
            }
            if ($attrDepth > 0) {
                if ($txt === '[') {
                    $attrDepth++;
                } elseif ($txt === ']') {
                    $attrDepth = max(0, $attrDepth - 1);
                }
                continue;
            }
            if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT) {
                continue;
            }
            if (in_array($id, [T_FINAL, T_ABSTRACT, T_READONLY], true)) {
                $next = $this->findNextSignificantIndex($norm, $i + 1);
                $nextId = $next !== null ? $norm[$next]['id'] : null;
                if (in_array($nextId, [T_CLASS, T_FUNCTION, T_ENUM, T_FINAL, T_ABSTRACT, T_READONLY], true)) {
                    continue;
                }
            }
            return $i;
        }

        return $start;
    }

    /**
     * @param array<int, array{id: int|null, text: string, line: int, endLine: int}> $norm
     */
    private function isPreambleStatement(array $norm, int $start, int $end): bool
    {
        $firstId = $norm[$this->effectiveStarterIndex($norm, $start, $end)]['id'];
        if (in_array($firstId, [T_DECLARE, T_USE], true)) {
            return true;
        }
        if ($firstId === T_NAMESPACE) {
            $next = $this->findNextSignificantIndex($norm, $start + 1);
            return $next === null || $norm[$next]['id'] !== T_NS_SEPARATOR;
        }
        return false;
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
