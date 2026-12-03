<?php

namespace Eppitnic\Support;

/**
 * Whether this PHP can make HTTP requests. A host's php.ini often lists
 * `curl_exec` in `disable_functions` for the web server's PHP while the CLI's
 * does not, so the same code works from a shell and fails from the API.
 */
final class PhpCurl
{
    /** every curl function the registry and PowerDNS clients call */
    public const FUNCTIONS = ['curl_init', 'curl_setopt', 'curl_setopt_array', 'curl_exec', 'curl_getinfo', 'curl_error'];

    private static ?string $forced = null;

    /** Test seam: the answer problem() gives, instead of the real state. */
    public static function useProblem(?string $message): void {
        self::$forced = $message;
    }

    /** What stops this PHP from making HTTP requests, or null if nothing does. */
    public static function problem(): ?string {
        if (self::$forced !== null) {
            return self::$forced;
        }

        // a function in disable_functions is not defined in PHP 8
        $unavailable = array_values(array_filter(self::FUNCTIONS, fn (string $f): bool => ! function_exists($f)));

        return self::describe(extension_loaded('curl'), $unavailable);
    }

    /**
     * @param string[] $unavailable the FUNCTIONS this PHP does not have
     */
    public static function describe(bool $loaded, array $unavailable): ?string {
        $php = 'this PHP (' . PHP_VERSION . ', ' . PHP_SAPI . ')';

        if ( ! $loaded) {
            return "{$php} has no curl extension: install php" . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '-curl for it';
        }
        if ($unavailable !== []) {
            return "{$php} has " . implode(', ', $unavailable) . ' disabled: remove '
                . (count($unavailable) === 1 ? 'it' : 'them') . " from disable_functions in this PHP's configuration";
        }

        return null;
    }
}
