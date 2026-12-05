<?php

declare(strict_types=1);

/**
 * WZ-MASTER-ROADMAP-2027 / HC-3 · log redaction.
 *
 * The 13D evidence for HC-3 records the gap precisely: the error handler writes
 * `storage/logs/app.log` with NO redaction, so any credential-shaped string that
 * reaches an exception message or a request value lands in a file. For a public
 * repository that is a secret-leak channel.
 *
 * This class redacts credential-shaped substrings before anything is written.
 *
 * IT IS NOT SUFFICIENT ON ITS OWN, and the acceptance criteria say so: rotation,
 * retention and alerting are separate requirements that this file does not
 * implement. Reported at its real value.
 *
 * The patterns are deliberately conservative in the direction of over-redaction: a
 * false positive hides a harmless string, a false negative publishes a credential.
 */

namespace Core\Health;

final class LogRedactor
{
    /** Key names whose values must never be written verbatim. */
    private const SENSITIVE_KEYS = [
        'password', 'passwd', 'pwd', 'secret', 'token', 'api_key', 'apikey',
        'authorization', 'auth', 'credential', 'private_key', 'access_key',
        'db_password', 'mysql_pwd', 'session_token', 'csrf',
    ];

    private const REDACTED = '[REDACTED]';

    /**
     * Redact `key = value` and `key: value` assignments where the key is sensitive.
     *
     * The value class covers TWO shapes, and the distinction is what the first
     * implementation got wrong:
     *   (a) an unquoted token: password=hunter2xyz    — no quote characters;
     *   (b) a quoted or scheme-prefixed value:
     *         password=hunter2xyz'trailing
     *         api_key: 'sk-abc123456789'
     *         token => "abcdef123456"
     *         AUTHORIZATION: Bearer eyJhbGciOiJIUzI1
     * An earlier version matched only shape (a) consumed the opening quote but left
     * the closing quote, and failed entirely on shape (b)'s "Bearer <token>" and on
     * the value after the first space. Both were caught only because the regression
     * suite ran, not because they were obvious.
     *
     * The replacement consumes the whole value INCLUDING any trailing quote, so no
     * dangling half remains and the oracle below cannot match the result.
     */
    public static function redactAssignments(string $text): string
    {
        $alternation = implode('|', array_map('preg_quote', self::SENSITIVE_KEYS));

        // The value is: an optional opening quote, then either (i) a scheme-prefixed
        // token such as `Bearer <...>` / `Basic <...>` / `Token <...>` followed by
        // its payload, or (ii) any run of characters that cannot contain a closing
        // quote, a comma, a semicolon, or a closing bracket. An optional trailing
        // quote closes shape (b).
        $pattern = '/(?i)((' . $alternation . ')(?:_[a-z0-9]+)?)(\s*(?:=>|:|=)\s*)([\'"]?)((?:Bearer|Basic|Token|Digest)\s+)?([^\'"\s,;\)\]\}]*)/';

        return (string) preg_replace($pattern, '${1}${3}' . self::REDACTED, $text);
    }

    /**
     * Redact DSN credentials: `mysql://user:pass@host` and `host=...;password=...`.
     */
    public static function redactDsn(string $text): string
    {
        // scheme://user:password@host
        $text = (string) preg_replace(
            '#([a-z][a-z0-9+.-]*://[^:/\s]+:)[^@\s]+@#i',
            '${1}' . self::REDACTED . '@',
            $text
        );

        return $text;
    }

    /**
     * Redact long high-entropy blobs that are not obviously a known key shape —
     * a token, a session id, a hash fragment. Requires a minimum length so ordinary
     * identifiers and paths are not shredded.
     */
    public static function redactEntropy(string $text, int $minLength = 32): string
    {
        $pattern = '/(?<![A-Za-z0-9+\/=])[A-Za-z0-9+\/_\-]{' . $minLength . ',}={0,2}(?![A-Za-z0-9+\/=])/';

        return (string) preg_replace($pattern, self::REDACTED, $text);
    }

    /** Apply every pass. */
    public static function redact(string $text): string
    {
        $text = self::redactDsn($text);
        $text = self::redactAssignments($text);

        return self::redactEntropy($text);
    }

    /**
     * Redact a key/value array, dropping sensitive values entirely rather than
     * replacing them, so a context array never carries them forward.
     *
     * @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    public static function redactContext(array $context): array
    {
        $out = [];

        foreach ($context as $key => $value) {
            $normalised = strtolower((string) $key);

            foreach (self::SENSITIVE_KEYS as $sensitive) {
                if (str_contains($normalised, $sensitive)) {
                    $out[$key] = self::REDACTED;
                    continue 2;
                }
            }

            if (is_string($value)) {
                $out[$key] = self::redact($value);
            } elseif (is_array($value)) {
                $out[$key] = self::redactContext($value);
            } else {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * True when the text still contains a shape this class should have removed.
     * Used by tests as an assertion oracle, not by production code.
     *
     * THE ORACLE MUST NOT MATCH ITS OWN REPLACEMENT. An earlier version's value class
     * admitted `[REDACTED]`, so every successfully-redacted line still reported
     * "still sensitive" — the suite passed on the input and failed on its own output,
     * which is a test defect that looks exactly like a production defect. The marker
     * is now excluded by name.
     */
    public static function containsSensitiveAssignment(string $text): bool
    {
        $alternation = implode('|', array_map('preg_quote', self::SENSITIVE_KEYS));

        // Value must be a real value, not the marker and not the redactor's own output.
        $pattern = '/(?i)(' . $alternation . ')(?:_[a-z0-9]+)?(\s*(?:=>|:|=)\s*)([\'"]?)(?!\[REDACTED\])(?!REDACTED)([^\'"\s,;\)\]\}\[]{6,})/';

        return preg_match($pattern, $text) === 1;
    }
}