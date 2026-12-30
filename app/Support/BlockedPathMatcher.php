<?php

namespace App\Support;

class BlockedPathMatcher
{
    /**
     * @param  list<string>  $blockedPaths
     */
    public static function firstMatch(string $commandText, array $blockedPaths): ?string
    {
        foreach ($blockedPaths as $blockedPath) {
            if (str_contains($commandText, $blockedPath)) {
                return $blockedPath;
            }
        }

        return null;
    }
}
