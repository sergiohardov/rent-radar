<?php

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/*
 * Runs the real deploy/update.sh. GitHub is a small local server over a folder, the app is
 * a fake artisan that writes down its commands, the mail and the dump are small scripts.
 */

beforeEach(function () {
    $this->files = new Filesystem;
    $this->root = sys_get_temp_dir().'/deploy-'.bin2hex(random_bytes(6));

    foreach (['deploy', 'app/public', 'app/storage/logs', 'bin', 'github'] as $folder) {
        $this->files->makeDirectory("{$this->root}/{$folder}", recursive: true);
    }

    file_put_contents("{$this->root}/router.php", <<<'PHP'
        <?php
        $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        $file = __DIR__.'/github/'.str_replace('/releases/download/', '', $path);
        match (true) {
            $path === '/releases/latest' => header('Location: /releases/tag/'.file_get_contents(__DIR__.'/github/latest')),
            is_file($file) => readfile($file),
            default => http_response_code(404),
        };
        PHP);
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($probe, false);
    fclose($probe);
    $this->github = new Process([PHP_BINARY, '-S', $address, "{$this->root}/router.php"]);
    $this->github->start();
    $this->github->waitUntil(fn (string $type, string $output) => str_contains($output, 'started'));

    copy(__DIR__.'/../../../deploy/update.sh', "{$this->root}/deploy/update.sh");
    file_put_contents("{$this->root}/deploy/config", implode("\n", [
        "APP_DIR={$this->root}/app",
        'PHP='.PHP_BINARY,
        "GITHUB_URL=http://{$address}",
        'MAIL_FROM=bot@example.com',
        'MAIL_TO=me@example.com',
    ]));
    file_put_contents("{$this->root}/app/.env", "DB_HOST=localhost\nDB_PORT=3306\nDB_DATABASE=rent\nDB_USERNAME=rent\nDB_PASSWORD=\"p#ss\"\n");

    // The dump holds the settings it was given, to check them in a test
    executable("{$this->root}/bin/mariadb-dump", 'cat "${1#--defaults-extra-file=}"; [ ! -e "$(dirname "$0")/dump-fails" ]');
    // The address from the admin panel. Without the file it fails, as when the database does not answer
    executable("{$this->root}/bin/mariadb", 'cat "$(dirname "$0")/technical-email"');
    executable("{$this->root}/bin/sendmail", 'cat >> "$(dirname "$0")/../mail"');
});

afterEach(function () {
    $this->github->stop();
    $this->files->deleteDirectory($this->root);
});

function executable(string $path, string $script): void
{
    file_put_contents($path, "#!/usr/bin/env bash\n{$script}\n");
    chmod($path, 0755);
}

/** @param  array<string, string>  $files */
function publishRelease(string $version, array $files = [], ?string $checksum = null): void
{
    $root = test()->root;
    $source = "{$root}/source";
    test()->files->deleteDirectory($source);

    $files += [
        'version' => $version,
        'artisan' => <<<'PHP'
            <?php
            file_put_contents(__DIR__.'/../commands', trim(file_get_contents(__DIR__.'/version')).' '.$argv[1]."\n", FILE_APPEND);
            exit(is_file(__DIR__."/{$argv[1]}-fails") ? 1 : 0);
            PHP,
        'storage/logs/.gitignore' => '*',
        'public/index.php' => $version,
    ];
    foreach ($files as $name => $content) {
        test()->files->ensureDirectoryExists(dirname("{$source}/{$name}"));
        file_put_contents("{$source}/{$name}", $content);
    }

    $release = "{$root}/github/{$version}";
    test()->files->ensureDirectoryExists($release);
    (new Process(['tar', '-czf', "{$release}/rent-radar.tar.gz", '-C', $source, '.']))->mustRun();
    $checksum ??= hash_file('sha256', "{$release}/rent-radar.tar.gz");
    file_put_contents("{$release}/rent-radar.tar.gz.sha256", "{$checksum}  rent-radar.tar.gz\n");
    file_put_contents("{$root}/github/latest", $version);
}

function runUpdate(): Process
{
    $root = test()->root;
    $process = new Process(['bash', "{$root}/deploy/update.sh"], env: ['PATH' => "{$root}/bin:".getenv('PATH')]);
    $process->run();

    return $process;
}

/** @return list<string> the artisan commands since the last call */
function artisanCommands(): array
{
    $file = test()->root.'/commands';
    if (! is_file($file)) {
        return [];
    }
    $commands = file($file, FILE_IGNORE_NEW_LINES);
    unlink($file);

    return $commands;
}

function appVersion(): string
{
    return file_get_contents(test()->root.'/app/version');
}

test('the first release is installed into an empty folder', function () {
    publishRelease('v0.1.0');

    expect(runUpdate()->getExitCode())->toBe(0)
        ->and(appVersion())->toBe('v0.1.0')
        ->and(artisanCommands())->toBe(['v0.1.0 migrate', 'v0.1.0 optimize', 'v0.1.0 up'])
        ->and(file_get_contents("{$this->root}/mail"))->toContain('To: me@example.com', 'v0.1.0 is installed');
});

test('the letter goes to the address from the admin panel', function () {
    file_put_contents("{$this->root}/bin/technical-email", "tech@example.com\n");
    publishRelease('v0.1.0');

    runUpdate();

    expect(file_get_contents("{$this->root}/mail"))->toContain("To: tech@example.com\nSubject: Rent Radar: v0.1.0 is installed")
        ->and("{$this->root}/deploy/database.cnf")->not->toBeFile();
});

test('without an address in the admin panel there is no letter', function (string $inDatabase) {
    file_put_contents("{$this->root}/bin/technical-email", $inDatabase);
    publishRelease('v0.1.0');

    $process = runUpdate();

    expect($process->getExitCode())->toBe(0)
        ->and($process->getOutput())->toContain('v0.1.0 is installed')
        ->and("{$this->root}/mail")->not->toBeFile();
})->with(['empty' => "\n", 'no row' => '']);

test('nothing happens while the latest release is the installed one', function () {
    publishRelease('v0.1.0');
    runUpdate();
    artisanCommands();

    $process = runUpdate();

    expect($process->getExitCode())->toBe(0)
        ->and($process->getOutput())->toBe('')
        ->and(artisanCommands())->toBe([]);
});

test('a new release replaces the code and keeps what belongs to the hosting', function () {
    publishRelease('v0.1.0', ['old.php' => 'old', 'bootstrap/cache/.gitignore' => '*']);
    runUpdate();
    artisanCommands();
    $kept = ['.env', 'storage/logs/laravel.log', 'public/.user.ini', 'public/php.ini', 'public/.well-known/check', 'public/cgi-bin/x'];
    foreach (array_slice($kept, 1) as $name) {
        $this->files->ensureDirectoryExists(dirname("{$this->root}/app/{$name}"));
        file_put_contents("{$this->root}/app/{$name}", 'mine');
    }
    file_put_contents("{$this->root}/app/bootstrap/cache/config.php", 'cached by the old version');

    publishRelease('v0.2.0', ['bootstrap/cache/.gitignore' => '*']);
    runUpdate();

    expect(appVersion())->toBe('v0.2.0')
        ->and(artisanCommands())->toBe(['v0.1.0 down', 'v0.2.0 migrate', 'v0.2.0 optimize', 'v0.2.0 up'])
        ->and("{$this->root}/app/old.php")->not->toBeFile()
        ->and("{$this->root}/app/bootstrap/cache/config.php")->not->toBeFile();
    foreach ($kept as $name) {
        expect("{$this->root}/app/{$name}")->toBeFile();
    }
});

test('a request in the middle of the update does not leave the packages of the old version', function () {
    publishRelease('v0.1.0', ['bootstrap/cache/.gitignore' => '*']);
    runUpdate();
    publishRelease('v0.2.0', ['bootstrap/cache/.gitignore' => '*']);
    // /up answers in maintenance mode too, and Laravel writes the list of packages when there is none
    $rsync = trim((new Process(['which', 'rsync']))->mustRun()->getOutput());
    executable("{$this->root}/bin/rsync", "{$rsync} \"\$@\" && echo old > {$this->root}/app/bootstrap/cache/packages.php");

    runUpdate();

    expect(appVersion())->toBe('v0.2.0')
        ->and("{$this->root}/app/bootstrap/cache/packages.php")->not->toBeFile()
        ->and("{$this->root}/app/bootstrap/cache/.gitignore")->toBeFile();
});

test('the database is saved before the update, five copies are kept', function () {
    foreach (range(1, 7) as $n) {
        $this->files->ensureDirectoryExists("{$this->root}/deploy/backups");
        file_put_contents("{$this->root}/deploy/backups/2026010{$n}-000000-before-v0.0.{$n}.sql.gz", '');
    }
    publishRelease('v0.1.0');

    runUpdate();

    $backups = glob("{$this->root}/deploy/backups/*.sql.gz");
    expect($backups)->toHaveCount(5)
        ->and(end($backups))->toEndWith('-before-v0.1.0.sql.gz')
        ->and(gzdecode(file_get_contents(end($backups))))->toContain('user="rent"', 'password="p#ss"')
        ->and(substr(sprintf('%o', fileperms(end($backups))), -3))->toBe('600')
        ->and("{$this->root}/deploy/database.cnf")->not->toBeFile();
});

test('marking an older release as the latest rolls the code back', function () {
    publishRelease('v0.1.0');
    runUpdate();
    publishRelease('v0.2.0');
    runUpdate();

    publishRelease('v0.1.0');
    runUpdate();

    expect(appVersion())->toBe('v0.1.0');
});

test('a failed update returns the previous code and is not tried again', function (string $command) {
    publishRelease('v0.1.0');
    runUpdate();
    artisanCommands();
    publishRelease('v0.2.0', ["{$command}-fails" => '']);

    expect(runUpdate()->getExitCode())->toBe(1)
        ->and(appVersion())->toBe('v0.1.0')
        ->and("{$this->root}/app/{$command}-fails")->not->toBeFile()
        ->and(array_slice(artisanCommands(), -2))->toBe(['v0.1.0 optimize', 'v0.1.0 up'])
        ->and(file_get_contents("{$this->root}/mail"))->toContain('v0.2.0 failed, v0.1.0 is back');

    runUpdate();
    expect(artisanCommands())->toBe([]);

    // The next version is installed as usual
    publishRelease('v0.2.1');
    runUpdate();
    expect(appVersion())->toBe('v0.2.1');
})->with(['migrate', 'optimize']);

test('a damaged archive does not touch the app', function () {
    publishRelease('v0.1.0');
    runUpdate();
    artisanCommands();
    publishRelease('v0.2.0', checksum: str_repeat('0', 64));

    expect(runUpdate()->getExitCode())->toBe(1)
        ->and(appVersion())->toBe('v0.1.0')
        ->and(artisanCommands())->toBe([])
        ->and(file_get_contents("{$this->root}/mail"))->toContain('the archive is damaged');
});

test('without a copy of the database nothing is installed', function () {
    publishRelease('v0.1.0');
    runUpdate();
    artisanCommands();
    touch("{$this->root}/bin/dump-fails");
    publishRelease('v0.2.0');

    expect(runUpdate()->getExitCode())->toBe(1)
        ->and(appVersion())->toBe('v0.1.0')
        ->and(artisanCommands())->toBe(['v0.1.0 down', 'v0.1.0 up']);
});

test('an interrupted download is tried again', function () {
    publishRelease('v0.1.0');
    $archive = "{$this->root}/github/v0.1.0/rent-radar.tar.gz";
    rename($archive, "{$archive}-away");
    expect(runUpdate()->getExitCode())->toBe(1);

    rename("{$archive}-away", $archive);
    runUpdate();

    expect(appVersion())->toBe('v0.1.0');
});

test('two updates do not run at the same time', function () {
    publishRelease('v0.1.0');
    $lock = fopen("{$this->root}/deploy/update.lock", 'w');
    flock($lock, LOCK_EX);

    expect(runUpdate()->getExitCode())->toBe(0)
        ->and("{$this->root}/app/version")->not->toBeFile();
});

test('the update waits until the scheduler finishes', function () {
    publishRelease('v0.1.0');
    $scheduler = new Process(['flock', '--shared', "{$this->root}/deploy/app.lock", 'sh', '-c', "echo ready; sleep 1; echo scheduler >> {$this->root}/commands"]);
    $scheduler->start();
    $scheduler->waitUntil(fn (string $type, string $output) => str_contains($output, 'ready'));

    runUpdate();

    expect(artisanCommands()[0])->toBe('scheduler');
});

test('the database password does not get into the output', function () {
    publishRelease('v0.1.0');

    $process = runUpdate();

    expect($process->getOutput().$process->getErrorOutput())->not->toContain('p#ss');
});
