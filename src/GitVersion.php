<?php

namespace Pepeloper\Owl;

/**
 * Reads the short commit SHA of a git checkout straight from its ".git"
 * files, without running git: HEAD, then the loose ref or packed-refs.
 */
final class GitVersion
{
    public const LENGTH = 7;

    public static function detect(string $basePath): ?string
    {
        $gitDir = self::gitDir(rtrim($basePath, '/'));

        if ($gitDir === null) {
            return null;
        }

        $head = self::read($gitDir.'/HEAD');

        if ($head === null) {
            return null;
        }

        if (str_starts_with($head, 'ref:')) {
            $sha = self::resolve($gitDir, trim(substr($head, 4)));
        } else {
            $sha = $head;
        }

        return $sha !== null && preg_match('/^[0-9a-f]{40}([0-9a-f]{24})?$/', $sha)
            ? substr($sha, 0, self::LENGTH)
            : null;
    }

    /**
     * ".git" is a directory, or a file pointing to one (worktrees, submodules).
     */
    private static function gitDir(string $basePath): ?string
    {
        $git = $basePath.'/.git';

        if (is_dir($git)) {
            return $git;
        }

        $pointer = is_file($git) ? self::read($git) : null;

        if ($pointer === null || ! str_starts_with($pointer, 'gitdir:')) {
            return null;
        }

        $dir = trim(substr($pointer, 7));

        if (! str_starts_with($dir, '/')) {
            $dir = $basePath.'/'.$dir;
        }

        return is_dir($dir) ? $dir : null;
    }

    private static function resolve(string $gitDir, string $ref): ?string
    {
        if (! str_starts_with($ref, 'refs/') || str_contains($ref, '..')) {
            return null;
        }

        // Worktrees keep shared refs in the main repository's git dir.
        $dirs = [$gitDir];
        $common = self::read($gitDir.'/commondir');

        if ($common !== null) {
            $dirs[] = str_starts_with($common, '/') ? $common : $gitDir.'/'.$common;
        }

        foreach ($dirs as $dir) {
            $sha = self::read($dir.'/'.$ref);

            if ($sha !== null) {
                return $sha;
            }
        }

        foreach ($dirs as $dir) {
            $sha = self::packed($dir.'/packed-refs', $ref);

            if ($sha !== null) {
                return $sha;
            }
        }

        return null;
    }

    private static function packed(string $file, string $ref): ?string
    {
        $contents = self::read($file);

        if ($contents === null) {
            return null;
        }

        foreach (explode("\n", $contents) as $line) {
            $parts = explode(' ', trim($line), 2);

            if (count($parts) === 2 && $parts[1] === $ref) {
                return $parts[0];
            }
        }

        return null;
    }

    private static function read(string $file): ?string
    {
        if (! is_file($file) || ! is_readable($file)) {
            return null;
        }

        $contents = @file_get_contents($file);

        return $contents === false || trim($contents) === '' ? null : trim($contents);
    }
}
