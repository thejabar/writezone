<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Core\Database\Connection;
use PDO;

/**
 * WZ-AZ-26 / WP-15: the profile boundary (domain B).
 *
 * Owns the profile-edit contract and the contribution-history reads, so the
 * rules live in one place and the controller stays a thin HTTP mapping:
 *
 *   - Profile fields are validated and normalised here, at the service
 *     boundary, before anything is saved (BT3-03). A profile field is a
 *     CLAIM, never an authority: no field here grants a permission, and the
 *     update is owner-scoped by construction - the caller passes the
 *     authenticated user id, never a request-supplied one, so cross-user
 *     modification is structurally impossible (BT3-09).
 *   - Expertise and interests are user-provided claims stored as JSON arrays
 *     of strings. They are NOT verified credentials - no credential-
 *     verification system is introduced (the directive is explicit). Each
 *     item is trimmed, control-stripped, length-capped, and deduplicated
 *     case-insensitively (first casing wins); the list is capped.
 *   - Contribution counts are PUBLIC-SCOPE and composed at the query level:
 *     each count applies the same visibility predicate the corresponding
 *     read surface uses (published/public/unrestricted for writs; public,
 *     non-removed, unrestricted for questions and discussions; visible
 *     answers to public questions). A count therefore never includes
 *     content the viewer may not see, so it cannot become an information-
 *     leak channel (BT3-05). Drafts, restricted, private and inaccessible
 *     material are excluded by the queries themselves, not by a view.
 *
 * No duplicate service: there was no profile service before; this is the one.
 */
final class ProfileService
{
    public const NAME_MAX = 100;    // users.display_name is varchar(100)
    public const BIO_MAX = 2000;    // a stated bound; the column is TEXT
    public const TAG_MAX_ITEMS = 20;
    public const TAG_MAX_LENGTH = 50;

    /**
     * Validate and normalise one list of profile tags (expertise or
     * interests) from raw form input. Accepts an array or a delimited string;
     * returns a clean, deduplicated, bounded array of strings.
     *
     * @return array<int,string>
     */
    public static function normalizeTags(mixed $input): array
    {
        $raw = is_array($input) ? $input : preg_split('/[,\r\n]+/', (string) $input);
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        $seen = [];
        foreach ($raw as $item) {
            if (! is_string($item)) {
                continue;
            }
            // Strip control characters, trim, collapse internal whitespace.
            $clean = preg_replace('/[\x00-\x1F\x7F]/u', '', $item) ?? '';
            $clean = trim(preg_replace('/\s+/u', ' ', $clean) ?? '');
            if ($clean === '') {
                continue;
            }
            // Over-long items are trimmed to the cap, not rejected - a profile
            // field is not worth discarding a user's input over; the cap keeps
            // storage and rendering bounded.
            if (mb_strlen($clean) > self::TAG_MAX_LENGTH) {
                $clean = mb_substr($clean, 0, self::TAG_MAX_LENGTH);
            }
            $key = mb_strtolower($clean);
            if (isset($seen[$key])) {
                continue; // dedupe case-insensitively; first casing wins
            }
            $seen[$key] = true;
            $out[] = $clean;
            if (count($out) >= self::TAG_MAX_ITEMS) {
                break; // the list is bounded
            }
        }

        return $out;
    }

    /**
     * Decode a stored JSON tag column into a clean array for rendering.
     *
     * @return array<int,string>
     */
    public static function decodeTags(?string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }
        $decoded = json_decode($json, true);

        return is_array($decoded) ? self::normalizeTags($decoded) : [];
    }

    /**
     * Validate and normalise the full profile-edit payload.
     *
     * @param array<string,mixed> $input
     * @return array{fields:array<string,mixed>, errors:array<int,string>}
     */
    public static function normalizeProfile(array $input): array
    {
        $errors = [];

        $displayName = trim((string) ($input['display_name'] ?? ''));
        if (mb_strlen($displayName) > self::NAME_MAX) {
            $errors[] = 'Display name must be at most ' . self::NAME_MAX . ' characters.';
            $displayName = mb_substr($displayName, 0, self::NAME_MAX);
        }

        $bio = trim((string) ($input['bio'] ?? ''));
        if (mb_strlen($bio) > self::BIO_MAX) {
            $errors[] = 'Bio must be at most ' . self::BIO_MAX . ' characters.';
            $bio = mb_substr($bio, 0, self::BIO_MAX);
        }

        $expertise = self::normalizeTags($input['expertise'] ?? '');
        $interests = self::normalizeTags($input['interests'] ?? '');

        return [
            'fields' => [
                'display_name' => $displayName,
                'bio' => $bio,
                'expertise' => $expertise,
                'interests' => $interests,
            ],
            'errors' => $errors,
        ];
    }

    /**
     * Save the profile fields for the owner.
     *
     * Owner-scoped BY CONSTRUCTION: $userId is the authenticated user id
     * supplied by the caller (the controller passes Auth::id(), never request
     * input), so this can only ever write the caller's own profile. The
     * identity and authentication columns (username, handle, email, password)
     * are NOT in the update set - the account identity contract is preserved
     * (directive 4A). Account state is the middleware's concern (WP-13):
     * a closed account never reaches here because its session is refused.
     *
     * @param array<string,mixed> $input
     * @return array{ok:bool, errors:array<int,string>}
     */
    public static function updateProfile(int $userId, array $input): array
    {
        $normalized = self::normalizeProfile($input);
        if ($normalized['errors'] !== []) {
            return ['ok' => false, 'errors' => $normalized['errors']];
        }

        $fields = $normalized['fields'];
        User::updateById($userId, [
            'display_name' => $fields['display_name'],
            'bio' => $fields['bio'],
            'expertise' => $fields['expertise'] === [] ? null : json_encode($fields['expertise'], JSON_UNESCAPED_UNICODE),
            'interests' => $fields['interests'] === [] ? null : json_encode($fields['interests'], JSON_UNESCAPED_UNICODE),
        ]);

        return ['ok' => true, 'errors' => []];
    }

    /**
     * Public-scope contribution counts, composed at the query level.
     *
     * Every count applies the visibility predicate its read surface uses, so
     * a count never includes content the viewer may not see and cannot become
     * an information-leak channel. Restricted material is excluded by the
     * queries themselves (the moderated_subjects NOT EXISTS each read surface
     * composes). Answers ride their question's visibility (an answer is only
     * as visible as the question it answers).
     *
     * @return array{writs:int, questions:int, answers:int, discussions:int}
     */
    public static function contributionCounts(int $userId): array
    {
        $pdo = Connection::getInstance();

        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM writs w
             WHERE w.user_id = :u
               AND w.status = 'published'
               AND w.visibility = 'public'
               AND NOT EXISTS (
                   SELECT 1 FROM moderated_subjects ms
                   WHERE ms.subject_type = 'writ' AND ms.subject_id = w.id AND ms.restricted = 1
               )"
        );
        $stmt->execute([':u' => $userId]);
        $writs = (int) $stmt->fetchColumn();

        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM questions q
             WHERE q.author_id = :u
               AND q.status <> 'removed'
               AND q.visibility = 'public'
               AND NOT EXISTS (
                   SELECT 1 FROM moderated_subjects ms
                   WHERE ms.subject_type = 'question' AND ms.subject_id = q.id AND ms.restricted = 1
               )"
        );
        $stmt->execute([':u' => $userId]);
        $questions = (int) $stmt->fetchColumn();

        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM answers a
             INNER JOIN questions q ON q.id = a.question_id
             WHERE a.author_id = :u
               AND a.status = 'visible'
               AND q.status <> 'removed'
               AND q.visibility = 'public'
               AND NOT EXISTS (
                   SELECT 1 FROM moderated_subjects ms
                   WHERE ms.subject_type = 'question' AND ms.subject_id = q.id AND ms.restricted = 1
               )"
        );
        $stmt->execute([':u' => $userId]);
        $answers = (int) $stmt->fetchColumn();

        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM discussions d
             WHERE d.author_id = :u
               AND d.status <> 'removed'
               AND d.visibility = 'public'
               AND NOT EXISTS (
                   SELECT 1 FROM moderated_subjects ms
                   WHERE ms.subject_type = 'discussion' AND ms.subject_id = d.id AND ms.restricted = 1
               )"
        );
        $stmt->execute([':u' => $userId]);
        $discussions = (int) $stmt->fetchColumn();

        return [
            'writs' => $writs,
            'questions' => $questions,
            'answers' => $answers,
            'discussions' => $discussions,
        ];
    }
}