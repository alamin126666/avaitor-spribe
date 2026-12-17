<?php
declare(strict_types=1);

namespace Avaaitor\Core;

/**
 * Splits a .sql file into executable statements.
 *
 * A naive `preg_split('/;\s*[\r\n]+/')` breaks on this project's schema because
 * every statement is preceded by a `-- comment` block, so each chunk starts with
 * `--` and gets skipped — the schema silently never runs.
 *
 * This runner strips comments first, then splits on real statement terminators
 * while respecting single/double quotes, backticks and DELIMITER blocks.
 */
final class SqlRunner
{
    /**
     * @return array<int,string> Executable SQL statements (no comments, no empties).
     */
    public static function split(string $sql): array
    {
        $sql = self::stripComments($sql);

        $statements = [];
        $buffer     = '';
        $length     = strlen($sql);
        $quote      = null;   // ', " or `
        $delimiter  = ';';

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];

            /* ---- inside a quoted string: copy verbatim ---- */
            if ($quote !== null) {
                $buffer .= $char;
                if ($char === '\\' && $quote !== '`' && $i + 1 < $length) {
                    $buffer .= $sql[++$i];
                    continue;
                }
                if ($char === $quote) {
                    // Doubled quote ('' or "") is an escaped quote, not a terminator.
                    if ($i + 1 < $length && $sql[$i + 1] === $quote) {
                        $buffer .= $sql[++$i];
                        continue;
                    }
                    $quote = null;
                }
                continue;
            }

            /* ---- DELIMITER directive (stored procedures / triggers) ---- */
            if (($char === 'D' || $char === 'd') && preg_match('/\Gdelimiter\s+(\S+)/i', $sql, $m, 0, $i)) {
                $delimiter = $m[1];
                $i        += strlen($m[0]) - 1;
                $buffer    = rtrim($buffer);
                continue;
            }

            /* ---- opening quote ---- */
            if ($char === "'" || $char === '"' || $char === '`') {
                $quote   = $char;
                $buffer .= $char;
                continue;
            }

            /* ---- statement terminator ---- */
            if ($delimiter !== ';' && substr($sql, $i, strlen($delimiter)) === $delimiter) {
                $statements[] = trim($buffer);
                $buffer       = '';
                $i           += strlen($delimiter) - 1;
                continue;
            }

            if ($char === ';') {
                $statements[] = trim($buffer);
                $buffer       = '';
                continue;
            }

            $buffer .= $char;
        }

        if (trim($buffer) !== '') {
            $statements[] = trim($buffer);
        }

        return array_values(array_filter(
            $statements,
            static fn(string $s): bool => $s !== ''
        ));
    }

    /**
     * Remove `-- line`, `# line` and `/* block *​/` comments outside of strings.
     */
    private static function stripComments(string $sql): string
    {
        $out    = '';
        $length = strlen($sql);
        $quote  = null;

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];

            if ($quote !== null) {
                $out .= $char;
                if ($char === '\\' && $quote !== '`' && $i + 1 < $length) {
                    $out .= $sql[++$i];
                    continue;
                }
                if ($char === $quote) {
                    if ($i + 1 < $length && $sql[$i + 1] === $quote) {
                        $out .= $sql[++$i];
                        continue;
                    }
                    $quote = null;
                }
                continue;
            }

            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
                $out  .= $char;
                continue;
            }

            // -- line comment (must be followed by whitespace or EOL)
            if ($char === '-' && substr($sql, $i, 2) === '--'
                && ($i + 2 >= $length || ctype_space($sql[$i + 2]))) {
                while ($i < $length && $sql[$i] !== "\n") {
                    $i++;
                }
                $out .= "\n";
                continue;
            }

            // # line comment
            if ($char === '#') {
                while ($i < $length && $sql[$i] !== "\n") {
                    $i++;
                }
                $out .= "\n";
                continue;
            }

            // /* block comment */
            if ($char === '/' && substr($sql, $i, 2) === '/*') {
                $end = strpos($sql, '*/', $i + 2);
                $i   = $end === false ? $length : $end + 1;
                $out .= ' ';
                continue;
            }

            $out .= $char;
        }

        return $out;
    }

    /**
     * Execute every statement in a .sql file.
     *
     * @return array{executed:int, failed:?string}
     */
    public static function runFile(Database $db, string $path): array
    {
        $sql = @file_get_contents($path);
        if ($sql === false) {
            return ['executed' => 0, 'failed' => "Cannot read {$path}"];
        }

        $executed = 0;
        foreach (self::split($sql) as $statement) {
            try {
                $db->run($statement);
                $executed++;
            } catch (\Throwable $e) {
                return ['executed' => $executed, 'failed' => $e->getMessage() . ' | SQL: ' . substr($statement, 0, 160)];
            }
        }

        return ['executed' => $executed, 'failed' => null];
    }
}
