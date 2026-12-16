<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\File;

abstract class TestCase extends BaseTestCase
{
    /** Each test gets its own backup folder, so tests never touch the real storage/app/backups. */
    protected string $backupFolder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->backupFolder = storage_path('framework/testing/backups/'.uniqid('', true));
        config(['nachal.backup.path' => $this->backupFolder]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->backupFolder);

        parent::tearDown();
    }
}
