<?php
// Route segments of the current request (BE-CORE-27).
//
// index.php splits the URL once and stores the segments here. Module files read them with
// route_param()/route_action() instead of the implicit $parts / $action variables that index.php
// used to leak into every `require`d module. Segment layout:
//   0 api · 1 v2 · 2 module · 3 action · 4 sub_action · 5 sub_id ...

final class Route {
    private static array $segments = [];

    /** Called once by index.php, after the `/v2/` → `/api/v2/` padding. */
    public static function set(array $segments): void {
        self::$segments = array_values($segments);
    }

    /** Segment $i as a string, or '' when the URL has no such segment. */
    public static function param(int $i): string {
        return (string)(self::$segments[$i] ?? '');
    }

    /** Segment $i, or null when the URL has no such segment. */
    public static function paramOrNull(int $i): ?string {
        return self::$segments[$i] ?? null;
    }
}

/** Segment $i of the current request, '' if missing. */
function route_param(int $i): string {
    return Route::param($i);
}

/** Segment $i of the current request, null if missing. */
function route_param_or_null(int $i): ?string {
    return Route::paramOrNull($i);
}

/** The `{action}` segment (index 3), '' if missing. */
function route_action(): string {
    return Route::param(3);
}
