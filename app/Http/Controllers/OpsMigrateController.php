<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;

/**
 * TEMPORARY (2026-12-01) — remove right after use.
 *
 * Runs `migrate` on the hosted database from inside a Vercel deployment: the DB
 * password is a Sensitive Vercel variable nobody can read back, and Vercel can't
 * run artisan from a shell. Guarded by a secret token (only its SHA-256 is here).
 *
 *   /_ops/migrate?token=…          dry run: migrate:status + the SQL it would run
 *   /_ops/migrate?token=…&run=1    runs migrate --force
 */
class OpsMigrateController extends Controller
{
    private const TOKEN_SHA256 = '51c866bc1676a3d42e0547149c792358d9d69085236fbb140fc9b50282c2e11c';

    public function __invoke(Request $request)
    {
        abort_unless(hash_equals(self::TOKEN_SHA256, hash('sha256', (string) $request->query('token'))), 404);

        @set_time_limit(60);

        $out = "== migrate:status\n";
        Artisan::call('migrate:status');
        $out .= Artisan::output();

        if ($request->boolean('run')) {
            $out .= "\n== migrate --force\n";
            Artisan::call('migrate', ['--force' => true]);
            $out .= Artisan::output();

            $out .= "\n== migrate:status (after)\n";
            Artisan::call('migrate:status');
            $out .= Artisan::output();
        } else {
            $out .= "\n== DRY RUN (nothing changed) — migrate --pretend\n";
            Artisan::call('migrate', ['--pretend' => true, '--force' => true]);
            $out .= Artisan::output();
        }

        return response($out, 200, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
    }
}
