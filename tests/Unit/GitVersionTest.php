<?php

use Illuminate\Support\Facades\File;
use Pepeloper\Owl\GitVersion;

const GIT_SHA = '9697bd6e6bbddd4c3c954c0cd8ef29135c1d4d1e';
const GIT_OTHER_SHA = '1234567e6bbddd4c3c954c0cd8ef29135c1d4d1e';

beforeEach(function () {
    $this->checkout = sys_get_temp_dir().'/owl-git-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->checkout);
});

afterEach(function () {
    File::deleteDirectory($this->checkout);
});

function gitFile(string $root, string $path, string $contents): void
{
    File::ensureDirectoryExists(dirname($root.'/'.$path));
    File::put($root.'/'.$path, $contents);
}

it('resolves a branch HEAD through its loose ref', function () {
    gitFile($this->checkout, '.git/HEAD', "ref: refs/heads/main\n");
    gitFile($this->checkout, '.git/refs/heads/main', GIT_SHA."\n");
    gitFile($this->checkout, '.git/packed-refs', GIT_OTHER_SHA." refs/heads/main\n");

    expect(GitVersion::detect($this->checkout))->toBe('9697bd6');
});

it('resolves a branch HEAD through packed-refs', function () {
    gitFile($this->checkout, '.git/HEAD', "ref: refs/heads/main\n");
    gitFile($this->checkout, '.git/packed-refs', implode("\n", [
        '# pack-refs with: peeled fully-peeled sorted ',
        GIT_OTHER_SHA.' refs/heads/develop',
        GIT_SHA.' refs/heads/main',
        '^'.GIT_OTHER_SHA,
        '',
    ]));

    expect(GitVersion::detect($this->checkout))->toBe('9697bd6');
});

it('reads a detached HEAD', function () {
    gitFile($this->checkout, '.git/HEAD', GIT_SHA."\n");

    expect(GitVersion::detect($this->checkout))->toBe('9697bd6');
});

it('follows a .git file to the real git dir', function () {
    gitFile($this->checkout, 'repo/worktrees/app/HEAD', "ref: refs/heads/main\n");
    gitFile($this->checkout, 'repo/worktrees/app/commondir', "../..\n");
    gitFile($this->checkout, 'repo/refs/heads/main', GIT_SHA."\n");
    gitFile($this->checkout, 'app/.git', "gitdir: ../repo/worktrees/app\n");

    expect(GitVersion::detect($this->checkout.'/app'))->toBe('9697bd6');
});

it('returns null without a .git directory', function () {
    expect(GitVersion::detect($this->checkout))->toBeNull()
        ->and(GitVersion::detect($this->checkout.'/missing'))->toBeNull();
});

it('returns null when HEAD cannot be resolved', function (string $head, ?string $packed) {
    gitFile($this->checkout, '.git/HEAD', $head);

    if ($packed !== null) {
        gitFile($this->checkout, '.git/packed-refs', $packed);
    }

    expect(GitVersion::detect($this->checkout))->toBeNull();
})->with([
    'empty HEAD' => ['', null],
    'unknown branch' => ["ref: refs/heads/main\n", GIT_OTHER_SHA." refs/heads/develop\n"],
    'not a sha' => ["not-a-sha\n", null],
    'ref outside refs/' => ["ref: ../../etc/passwd\n", null],
]);
