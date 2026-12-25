<?php

declare(strict_types=1);

/*
 * This file is a part of the Tutelar project.
 *
 * Copyright (c) 2022-present Valithor Obsidion <valithor@discordphp.org>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace Tutelar\Tests\Mesh;

use PHPUnit\Framework\TestCase;
use Tutelar\Mesh\MeshStateBackup;

/**
 * @covers \Tutelar\Mesh\MeshStateBackup
 */
final class MeshStateBackupTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tutelar-mesh-backup-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tmpDir);
    }

    public function testStrictAllowlistExcludesSecretsAndSymlinks(): void
    {
        $src = $this->tmpDir . DIRECTORY_SEPARATOR . 'src';
        $bak = $this->tmpDir . DIRECTORY_SEPARATOR . 'backups';
        mkdir($src, 0700, true);

        $statePath = $src . DIRECTORY_SEPARATOR . 'state.json';
        $modPath = $src . DIRECTORY_SEPARATOR . 'moderation.json';
        $auditPath = $src . DIRECTORY_SEPARATOR . 'rigmesh-audit.jsonl';
        $envPath = $src . DIRECTORY_SEPARATOR . '.env';
        $configPath = $src . DIRECTORY_SEPARATOR . 'config.json';
        $idPath = $src . DIRECTORY_SEPARATOR . 'rigmesh-identity.json';

        file_put_contents($statePath, '{"guilds":{}}');
        file_put_contents($modPath, '{"cases":[]}');
        file_put_contents($auditPath, "{\"seq\":1}\n");
        file_put_contents($envPath, 'TOKEN=fake-never-backup');
        file_put_contents($configPath, '{"token":"fake-never-backup"}');
        file_put_contents($idPath, '{"secret_key_b64":"fake-never-backup"}');

        $backup = new MeshStateBackup($bak, 'backup-test-peer', 4_194_304);
        $res = $backup->backup([
            'state.json' => $statePath,
            'moderation.json' => $modPath,
            'rigmesh-audit.jsonl' => $auditPath,
            '.env' => $envPath,
            'config.json' => $configPath,
            'rigmesh-identity.json' => $idPath,
        ], 'chk-unit-1');

        $this->assertTrue($res['ok']);
        $this->assertTrue($res['committed']);
        $this->assertSame(['moderation.json', 'rigmesh-audit.jsonl', 'state.json'], $res['files_included']);
        $this->assertSame(['.env', 'config.json', 'rigmesh-identity.json'], $res['files_skipped']);
        $this->assertSame(['chk-unit-1'], $backup->listCheckpoints());

        $chkDir = $bak . DIRECTORY_SEPARATOR . 'checkpoints' . DIRECTORY_SEPARATOR . 'chk-unit-1';
        $this->assertFileExists($chkDir . DIRECTORY_SEPARATOR . 'state.json');
        $this->assertFileExists($chkDir . DIRECTORY_SEPARATOR . 'moderation.json');
        $this->assertFileExists($chkDir . DIRECTORY_SEPARATOR . 'rigmesh-audit.jsonl');
        $this->assertFileExists($chkDir . DIRECTORY_SEPARATOR . MeshStateBackup::COMMIT_MARKER);
        $this->assertFileDoesNotExist($chkDir . DIRECTORY_SEPARATOR . '.env');
        $this->assertFileDoesNotExist($chkDir . DIRECTORY_SEPARATOR . 'config.json');
        $this->assertFileDoesNotExist($chkDir . DIRECTORY_SEPARATOR . 'rigmesh-identity.json');

        $self = $backup->selfTest();
        $this->assertTrue($self['ok']);
        $this->assertTrue($self['secrets_excluded']);
        $this->assertTrue($self['state_backed_up']);
    }

    public function testReusedCheckpointIdDiscardsStaleStagingFiles(): void
    {
        $src = $this->tmpDir . DIRECTORY_SEPARATOR . 'src2';
        $bak = $this->tmpDir . DIRECTORY_SEPARATOR . 'backups2';
        mkdir($src, 0700, true);
        $staleDir = $bak . DIRECTORY_SEPARATOR . 'staging' . DIRECTORY_SEPARATOR . 'chk-reuse';
        mkdir($staleDir, 0700, true);
        file_put_contents($staleDir . DIRECTORY_SEPARATOR . 'stale-leftover.txt', 'must-not-be-committed');

        $statePath = $src . DIRECTORY_SEPARATOR . 'state.json';
        file_put_contents($statePath, '{"clean":true}');

        $backup = new MeshStateBackup($bak, 'backup-test-peer', 4_194_304);
        $res = $backup->backup(['state.json' => $statePath], 'chk-reuse');

        $this->assertTrue($res['ok']);
        $chkDir = $bak . DIRECTORY_SEPARATOR . 'checkpoints' . DIRECTORY_SEPARATOR . 'chk-reuse';
        $this->assertFileExists($chkDir . DIRECTORY_SEPARATOR . 'state.json');
        $this->assertFileDoesNotExist($chkDir . DIRECTORY_SEPARATOR . 'stale-leftover.txt');
    }

    private function removeTree(string $dir): void
    {
        if (! is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->removeTree($path);
            }
        }
        @rmdir($dir);
    }
}
