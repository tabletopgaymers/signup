<?php

namespace App\Support;

use Illuminate\Support\Env;
use Symfony\Component\Process\Process;
use Throwable;

final class ReleaseMetadata
{
    /**
     * Return footer metadata from the current Local checkout when readable, or from deployment config.
     * The modified flag is based only on Git status, including untracked files.
     *
     * @return array{branch: string, revision: string, modified: bool}
     */
    public static function forFooter(): array
    {
        $configured = [
            'branch' => (string) config('release.branch'),
            'revision' => (string) config('release.revision'),
            'modified' => false,
        ];

        if (! app()->environment('local') || ! file_exists(base_path('.git'))) {
            return $configured;
        }

        try {
            $revision = self::git(['rev-parse', '--verify', 'HEAD']);
            $branch = self::git(['branch', '--show-current']);
            $status = self::git(['status', '--porcelain=v1', '--untracked-files=normal']);

            return [
                'branch' => $branch !== '' ? $branch : 'Detached HEAD',
                'revision' => $revision,
                'modified' => $status !== '',
            ];
        } catch (Throwable) {
            // Optional local metadata must not prevent the staff page from rendering.
            return $configured;
        }
    }

    /** Use the cached Stage marker only when any explicit runtime value agrees with it. */
    public static function preparationId(): ?string
    {
        $preparation = config('release.preparation_id');
        $runtime = Env::getRepository()->get('APP_PREPARATION_ID');

        return app()->environment('stage')
            && ($runtime === null || $runtime === $preparation)
            && is_string($preparation) && preg_match('/\A[0-9a-f]{32}\z/', $preparation) ? $preparation : null;
    }

    private static function git(array $arguments): string
    {
        $process = new Process(['git', '--no-optional-locks', '-C', base_path(), ...$arguments]);
        $process->setTimeout(2);
        $process->mustRun();

        return rtrim($process->getOutput(), "\r\n");
    }
}
