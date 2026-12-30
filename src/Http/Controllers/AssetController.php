<?php

namespace MahmoudMhamed\DbLens\Http\Controllers;

use Illuminate\Routing\Controller;

/**
 * Serves the bundled CSS and JS, so the dashboard loads nothing from a CDN and
 * the host app has nothing to publish. The URLs have no file extension: many
 * nginx setups answer *.css and *.js from disk without reaching Laravel.
 */
class AssetController extends Controller
{
    private const FILES = [
        'style' => ['dblens.css', 'text/css; charset=UTF-8'],
        'script' => ['alpine.min.js', 'text/javascript; charset=UTF-8'],
        'sql-editor' => ['sql-editor.min.js', 'text/javascript; charset=UTF-8'],
    ];

    /** The asset's URL, with a version that changes whenever the file does. */
    public static function url(string $asset): string
    {
        return route('dblens.asset', ['asset' => $asset, 'v' => substr(md5_file(self::path($asset)), 0, 12)]);
    }

    public function show(string $asset)
    {
        abort_unless(isset(self::FILES[$asset]), 404);

        return response()->file(self::path($asset), [
            'Content-Type' => self::FILES[$asset][1],
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private static function path(string $asset): string
    {
        return __DIR__ . '/../../../resources/dist/' . self::FILES[$asset][0];
    }
}
