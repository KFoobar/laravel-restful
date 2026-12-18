<?php

namespace KFoobar\Restful\Tests;

use Illuminate\Filesystem\Filesystem;

class InstallTest extends TestCase
{
    private string $project;
    private string $originalBase;
    private Filesystem $files;

    protected function setUp(): void
    {
        parent::setUp();
        $this->files = new Filesystem();
        $this->project = sys_get_temp_dir().'/restful-install-'.bin2hex(random_bytes(10));
        $this->originalBase = base_path();
        $this->files->makeDirectory($this->project, 0755, true);
        $this->app->setBasePath($this->project);
        $this->files->put(base_path('composer.phar'), <<<'SCRIPT'
<?php
file_put_contents('arguments', implode(PHP_EOL, array_slice($argv, 1)).PHP_EOL, FILE_APPEND);
exit((int) file_get_contents('status'));
SCRIPT
        );
        $this->files->put(base_path('composer.json'), '{"require":{"laravel/sanctum":"^3.2"}}');
        $this->files->put(base_path('status'), '0');
    }

    protected function tearDown(): void
    {
        $this->app->setBasePath($this->originalBase);
        $this->files->deleteDirectory($this->project);
        parent::tearDown();
    }

    public function testInstallAndPurgePreserveProjectFilesOnEveryRun(): void
    {
        $paths = ['app/Models/User.php', 'app/Providers/AppServiceProvider.php', 'routes/api.php', 'routes/web.php', 'public/robots.txt', 'resources/views/site.blade.php', 'resources/js/app.js', 'package.json', 'vite.config.js'];
        foreach ($paths as $path) {
            $this->files->ensureDirectoryExists(dirname(base_path($path)));
            $this->files->put(base_path($path), 'original '.$path);
        }
        $this->files->ensureDirectoryExists(resource_path('css'));

        $this->artisan('restful:install')->assertExitCode(0);
        $this->assertDirectoryExists(resource_path('css'));
        $this->assertFileExists(app_path('Models/Sanctum/PersonalAccessToken.php'));
        $this->assertFileExists(app_path('Models/Request/RequestLog.php'));
        $this->assertSame(['require', '--no-interaction', 'kfoobar/laravel-uuid:^1.0'], file(base_path('arguments'), FILE_IGNORE_NEW_LINES));
        $this->files->put(app_path('Models/Request/RequestLog.php'), 'customized model');

        $this->artisan('restful:install', ['--purge' => true])->assertExitCode(0);
        foreach ($paths as $path) {
            $this->assertSame('original '.$path, $this->files->get(base_path($path)));
        }
        $this->assertSame('customized model', $this->files->get(app_path('Models/Request/RequestLog.php')));
        $this->assertDirectoryDoesNotExist(resource_path('css'));
    }

    public function testComposerFailureStopsBeforeCopyingFilesOrPurging(): void
    {
        $this->files->put(base_path('status'), '23');
        $this->files->ensureDirectoryExists(resource_path('css'));
        $this->artisan('restful:install', ['--purge' => true])->expectsOutput('Composer failed. Package files have not been installed.')->assertExitCode(23);

        $this->assertFileDoesNotExist(app_path('Models/User.php'));
        $this->assertDirectoryExists(resource_path('css'));
    }

    public function testUnwritableLayoutStopsBeforeComposerOrCopying(): void
    {
        $this->files->ensureDirectoryExists(app_path());
        $this->files->put(app_path('Models'), 'existing file');
        try {
            $this->artisan('restful:install')->run();
            $this->fail('The installer accepted a file as a directory.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('writable directory', $error->getMessage());
        }

        $this->assertFileDoesNotExist(base_path('arguments'));
        $this->assertFileDoesNotExist(base_path('routes/api.php'));
    }

    public function testExistingConstraintsAndSymbolicLinksArePreserved(): void
    {
        $manifest = '{"require":{"laravel/sanctum":"3.3.3","kfoobar/laravel-uuid":"1.1.0"}}';
        $this->files->put(base_path('composer.json'), $manifest);
        $this->files->ensureDirectoryExists(base_path('routes'));
        symlink(base_path('uncreated.php'), base_path('routes/api.php'));
        $this->files->ensureDirectoryExists(base_path('elsewhere'));
        $this->files->ensureDirectoryExists(app_path());
        symlink(base_path('elsewhere'), app_path('Models'));

        $this->artisan('restful:install')->assertExitCode(0);
        $this->assertSame($manifest, $this->files->get(base_path('composer.json')));
        $this->assertFileDoesNotExist(base_path('arguments'));
        $this->assertFileDoesNotExist(base_path('uncreated.php'));
        $this->assertTrue(is_link(base_path('routes/api.php')));
        $this->assertSame([], $this->files->allFiles(base_path('elsewhere')));
    }

    public function testInstallPreservesDevelopmentDependenciesAndTheirConstraints(): void
    {
        $manifest = '{"require":{"kfoobar/laravel-uuid":"1.1.0"},"require-dev":{"laravel/sanctum":"2.15.1"}}';
        $this->files->put(base_path('composer.json'), $manifest);

        $this->artisan('restful:install')->assertExitCode(0);

        $this->assertSame($manifest, $this->files->get(base_path('composer.json')));
        $this->assertFileDoesNotExist(base_path('arguments'));
    }
}
