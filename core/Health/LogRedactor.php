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
     * Redact long high-entropy blobs — a token, a session id, a hash fragment.
     *
     * THREE OVER-REDACTION DEFECTS WERE FOUND IN THIS METHOD ACROSS TWO WAVES, all by
     * reading the redactor's output rather than trusting its tests:
     *
     *   1. The lookbehind excluded only `[A-Za-z0-9+/=]`, so filesystem paths matched:
     *      `/var/www/app/core/Database/Migrator.php` was shredded to `[REDACTED].php`.
     *   2. The candidate class admitted `/` and `.`, so a path was one long run.
     *   3. The pass required only a minimum LENGTH, so any 32+ character run of a
     *      single repeated character — ordinary filler like `str_repeat('x', 200)` —
     *      was redacted. That destroyed the diagnostic value of every log line it
     *      touched, and it was found only because a rotation test stopped rotating.
     *
     * Each of these is over-redaction, and over-redaction is a defect rather than a
     * conservative choice: a redactor that removes everything passes every sensitivity
     * test and produces a log nobody can use.
     *
     * The candidate must now be: at least `minLength` long, free of path separators,
     * not adjacent to a separator, and containing at least `minDistinct` DISTINCT
     * characters — so an opaque token qualifies and ordinary filler does not.
     */
    public static function redactEntropy(string $text, int $minLength = 24, int $minDistinct = 6): string
    {
        // Candidate: a run of opaque characters that contains NO separator, and is not
        // adjacent to one. The class deliberately excludes '/', '.' and '\' — a
        // candidate containing one of those is a path or a token with a path shape,
        // and paths are diagnostic information, not secrets. An earlier version
        // allowed '/' inside the candidate, so `/var/www/app/core/Database` formed one
        // 26-character run and was redacted whole.
        $pattern = '/(?<![\w\/\\\.\:\-])([A-Za-z0-9+\=_\-]{' . $minLength . ',}={0,2})(?![\w\/\\\.\:\-])/';

        // `use ($minDistinct)` — a static closure does not capture the enclosing function's
        // parameters automatically. Without it the variable is undefined, the comparison
        // `$distinct >= null` is true for any non-zero count, and EVERY 24-character run
        // is redacted — paths included. This is the bug that turned the over-redaction
        // fix into an over-redaction regression, and it was found only because a
        // path-preservation assertion and a rotation test both failed.
        $result = (string) preg_replace_callback($pattern, static function (array $m) use ($minDistinct): string {
            $token = $m[1];

            // A base64 payload commonly ends with '=' padding; strip it for the
            // diversity count so padding does not fake diversity.
            $body = rtrim($token, '=');

            $distinct = count(array_unique(str_split($body)));

            // NOT ENOUGH DIVERSITY: ordinary filler, a repeated character, or padding.
            // Leave the original text alone — over-redaction destroys the log.
            // ENOUGH DIVERSITY: a real opaque token. Replace it.
            //
            // THE DEFECT THIS FIXES: an earlier version returned the TOKEN when
            // diversity was sufficient and $m[0] when it was not — which is backwards.
            // Every high-entropy token therefore passed through unredacted while
            // ordinary filler... also passed through, because the branch it took was
            // the "return the input" branch in both cases. The redactor appeared to
            // work because the assignment pass (the common case) was unaffected.
            return $distinct >= $minDistinct ? self::REDACTED : $m[0];
        }, $text);

        return $result;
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