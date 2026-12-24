<?php

namespace App\Services;

use InvalidArgumentException;

class Payload
{
    /**
     * Accept the legacy {likes, revision} and current
     * {profile: {likes}, revision} shapes. Preserve the complete payload.
     *
     * @return array{0: int, 1: int, 2: array}
     */
    public static function parse(mixed $body): array
    {
        if (! is_array($body)) {
            throw new InvalidArgumentException('body_not_object');
        }

        if (array_key_exists('profile', $body)) {
            if (! is_array($body['profile'])) {
                throw new InvalidArgumentException('profile_not_object');
            }

            $profile = $body['profile'];
            $likes = array_key_exists('likes', $profile) ? $profile['likes'] : null;
        } else {
            $profile = $body;
            $likes = array_key_exists('likes', $body) ? $body['likes'] : null;
        }

        // Likes are whole-number counts. Accept integer JSON values, integral
        // numeric JSON floats (e.g. 0.0), and digit-only strings. Zero is valid.
        $validInteger = is_int($likes)
            || (is_float($likes) && is_finite($likes) && floor($likes) === $likes)
            || (is_string($likes) && preg_match('/^\d+$/D', $likes));

        if (! $validInteger || (float) $likes < 0) {
            throw new InvalidArgumentException('invalid_likes');
        }

        if ((float) $likes > PHP_INT_MAX) {
            throw new InvalidArgumentException('likes_out_of_range');
        }

        $likes = (int) $likes;

        $revision = $body['revision'] ?? null;
        if (! is_int($revision) || $revision < 1) {
            throw new InvalidArgumentException('invalid_revision');
        }

        return [$likes, $revision, $body];
    }
}
