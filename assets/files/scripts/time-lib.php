<?php
/**
 * time-lib.php
 * "Today" in the machine's own time zone. PHP's default zone is UTC, which
 * leaves date() a day behind the clock for part of every local day, so the
 * scripts that stamp a date into a page ask this instead.
 *
 * The zone comes from the TZ variable, /etc/timezone or the /etc/localtime
 * link, and failing those from the offset `date +%z` reports. If none of that
 * works the default stays UTC; nothing here ever fails the script.
 *
 * use_local_timezone() sets PHP's default zone, for scripts whose only dates
 * are "today". local_now() leaves the default alone, for sitebuild.php, which
 * also parses and prints other dates (feed dates, entries) that must not move.
 *
 * Used by publish.php, grid.php, sitebuild.php and touch-dates.php.
 */

/** The machine's zone as a PHP zone name, or null if it can't be worked out. */
function local_timezone_name(): ?string {
    static $name = false;
    if ($name !== false) {
        return $name;
    }
    $valid = static function (string $id): bool {
        try {
            new DateTimeZone($id);
            return $id !== '';
        } catch (Throwable $e) {
            return false;
        }
    };

    $name = null;
    $tz = getenv('TZ');
    if (is_string($tz) && $tz !== '') {
        // TZ overrides the system zone, so the files below don't apply.
        $id = ltrim($tz, ':');
        $name = $valid($id) ? $id : null;
    } else {
        $candidates = [];
        $file = @file_get_contents('/etc/timezone');
        if (is_string($file)) {
            $candidates[] = trim($file);
        }
        $link = @readlink('/etc/localtime');
        if (is_string($link) && preg_match('~zoneinfo/(.+)$~', $link, $m)) {
            $candidates[] = $m[1];
        }
        foreach ($candidates as $id) {
            if ($valid($id)) {
                $name = $id;
                break;
            }
        }
    }

    if ($name === null && PHP_OS_FAMILY !== 'Windows' && function_exists('shell_exec')) {
        // Some zone with the offset the shell reports right now.
        $z = trim((string) @shell_exec('date +%z 2>/dev/null'));
        if (preg_match('/^([+-])(\d{2})(\d{2})$/', $z, $m)) {
            $secs = ($m[1] === '-' ? -1 : 1) * ((int) $m[2] * 3600 + (int) $m[3] * 60);
            foreach ([0, 1] as $dst) {
                $id = timezone_name_from_abbr('', $secs, $dst);
                if (is_string($id) && $valid($id)) {
                    $name = $id;
                    break;
                }
            }
        }
    }
    return $name;
}

/** Make PHP's default time zone the machine's own, if it can be found. */
function use_local_timezone(): void {
    $name = local_timezone_name();
    if ($name !== null) {
        date_default_timezone_set($name);
    }
}

/** The current moment in the machine's zone, without touching PHP's default zone. */
function local_now(): DateTimeImmutable {
    return new DateTimeImmutable('now', new DateTimeZone(local_timezone_name() ?? date_default_timezone_get()));
}
