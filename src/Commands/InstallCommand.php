<?php

namespace KFoobar\Restful\Commands;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use RuntimeException;
use Symfony\Component\Process\Process;

class InstallCommand extends Command
{
    protected $signature = 'restful:install {--P|purge : Remove empty frontend directories}';

    protected $description = 'Installs Laravel Restful';

    /** @return int */
    public function handle()
    {
        $files = $this->laravel->make(Filesystem::class);
        $this->checkTargets($files);
        $status = $this->installDependencies($files);

        if ($status !== self::SUCCESS) {
            $this->error('Composer failed. Package files have not been installed.');

            return $status;
        }

        $this->installStubs($files);

        if ($this->option('purge') && !is_link(resource_path())) {
            foreach (['css', 'js', 'sass'] as $name) {
                $path = resource_path($name);
                if (is_dir($path) && !is_link($path) && scandir($path) === ['.', '..']) {
                    rmdir($path);
                }
            }
        }

        $this->info('Laravel Restful installed successfully.');

        return self::SUCCESS;
    }

    private function installDependencies(Filesystem $files): int
    {
        $manifest = json_decode($files->get(base_path('composer.json')), true, 512, JSON_THROW_ON_ERROR);
        $packages = array_diff_key([
            'kfoobar/laravel-uuid' => '^1.0',
            'laravel/sanctum' => '^2.15|^3.0',
        ], $manifest['require'] ?? [], $manifest['require-dev'] ?? []);

        if (!$packages) {
            return self::SUCCESS;
        }

        $command = is_file(base_path('composer.phar')) ? [PHP_BINARY, base_path('composer.phar')] : ['composer'];
        array_push($command, 'require', '--no-interaction');
        foreach ($packages as $name => $version) {
            $command[] = $name.':'.$version;
        }

        $process = new Process($command, base_path(), ['COMPOSER_MEMORY_LIMIT' => '-1']);
        $status = $process->setTimeout(null)->run(function (string $type, string $output): void {
            $this->output->write($output);
        });

        return $status < 0 ? self::FAILURE : $status;
    }

    private function installStubs(Filesystem $files): void
    {
        foreach ($this->targets($files) as [$source, $relative, $root, $path]) {
            $target = $root.'/'.$path;

            if ($this->linkedDirectory($root, $path)) {
                $this->warn('Skipped '.$relative.' because its directory is a symbolic link.');
                continue;
            }

            if ($this->copyMissing($files, $source, $target)) {
                continue;
            }

            if (is_link($target) || !is_file($target) || hash_file('sha256', $target) !== hash_file('sha256', $source)) {
                $this->warn('Kept existing '.$relative.'. Review the package stub for settings to merge.');
            }
        }
    }

    private function targets(Filesystem $files): iterable
    {
        foreach ($files->allFiles(__DIR__.'/../../stubs') as $stub) {
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', $stub->getRelativePathname());
            [$directory, $path] = explode('/', $relative, 2);
            $root = match ($directory) {
                'app' => app_path(),
                'public' => public_path(),
                default => base_path($directory),
            };

            yield [$stub->getPathname(), $relative, $root, $path];
        }
    }

    private function checkTargets(Filesystem $files): void
    {
        foreach ($this->targets($files) as [, $relative, $root, $path]) {
            if ($this->linkedDirectory($root, $path) || file_exists($root.'/'.$path) || is_link($root.'/'.$path)) {
                continue;
            }

            $parent = dirname($root.'/'.$path);
            while (!file_exists($parent)) {
                $parent = dirname($parent);
            }

            if (!is_dir($parent) || !is_writable($parent)) {
                throw new RuntimeException('Cannot install '.$relative.'. Its parent must be a writable directory.');
            }
        }
    }

    private function linkedDirectory(string $root, string $path): bool
    {
        $root = rtrim($root, '/\\');
        if (is_link($root)) {
            return true;
        }

        foreach (array_slice(explode('/', $path), 0, -1) as $directory) {
            $root .= '/'.$directory;
            if (is_link($root)) {
                return true;
            }
        }

        return false;
    }

    private function copyMissing(Filesystem $files, string $source, string $target): bool
    {
        if (file_exists($target) || is_link($target)) {
            return false;
        }

        $contents = $files->get($source);
        $files->ensureDirectoryExists(dirname($target));
        $file = @fopen($target, 'xb');

        if ($file === false) {
            if (file_exists($target) || is_link($target)) {
                return false;
            }

            throw new RuntimeException('Could not create '.$target.'.');
        }

        $complete = false;
        try {
            $complete = fwrite($file, $contents) === strlen($contents) && fflush($file);
            if (!$complete) {
                throw new RuntimeException('Could not write '.$target.'.');
            }
        } finally {
            fclose($file);
            if (!$complete) {
                unlink($target);
            }
        }

        return true;
    }
}
