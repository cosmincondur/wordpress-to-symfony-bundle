<?php

declare(strict_types=1);

namespace CosminCondur\WordPressToSymfonyBundle\WordPress;

/** Keep formatted ACF media, but never mirror expanded WP_Post or WP_User records. */
final class AcfReferences
{
    private const MARKERS = [
        'post_status', 'post_password', 'post_content', 'post_excerpt',
        'user_email', 'user_login', 'user_pass', 'user_nicename', 'user_registered',
    ];

    /** Embedded authors, terms and media can have ACF groups of their own. */
    public static function sanitize(array $payload): array
    {
        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $payload[$key] = $key === 'acf' ? self::field($value) : self::sanitize($value);
            }
        }

        return $payload;
    }

    private static function field(array $value): array|int|null
    {
        // WP_User may wrap its fields in "data", while ACF also returns flat records.
        $record = isset($value['ID']) && is_array($value['data'] ?? null) ? $value + $value['data'] : $value;
        foreach (self::MARKERS as $marker) {
            if (array_key_exists($marker, $record)) {
                $id = $record['ID'] ?? $record['id'] ?? null;
                if (is_int($id) || is_string($id)) {
                    return filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
                }

                return null;
            }
        }
        foreach ($value as $key => $child) {
            if (is_array($child)) {
                $value[$key] = self::field($child);
            }
        }

        return $value;
    }
}
