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
use Tutelar\Mesh\MeshAuditTrail;

/**
 * @covers \Tutelar\Mesh\MeshAuditTrail
 */
final class MeshAuditTrailTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tutelar-mesh-audit-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tmpDir);
    }

    public function testSignsPersistsVerifiesAndDetectsTampering(): void
    {
        $logPath = $this->tmpDir . DIRECTORY_SEPARATOR . 'audit.jsonl';
        $idPath = $this->tmpDir . DIRECTORY_SEPARATOR . 'identity.json';

        $trail = MeshAuditTrail::create($logPath, $idPath);
        $this->assertTrue($trail->isAvailable());
        $peerId = $trail->peerId();
        $this->assertNotNull($peerId);

        $r1 = $trail->record('123456', 'config.set', 'control', 'ok', [
            'setting' => 'log',
            'token' => 'secret-value-must-redact',
        ], 1700000000);
        $this->assertIsArray($r1);
        $this->assertSame(1, $r1['seq']);
        $this->assertNotSame('secret-value-must-redact', $r1['metadata']['token']);

        // Reload using persisted Ed25519 identity.
        $reloaded = MeshAuditTrail::create($logPath, $idPath);
        $this->assertSame($peerId, $reloaded->peerId());
        $reloaded->record('123456', 'mod.warn', 'control', 'ok', ['case_id' => 7], 1700000010);

        $verify = $reloaded->verify();
        $this->assertTrue($verify['ok']);
        $this->assertSame(2, $verify['entries_verified']);
        $this->assertSame($peerId, $verify['signer_peer_id']);

        // Tampering with the log breaks chain verification.
        $raw = (string) file_get_contents($logPath);
        file_put_contents($logPath, str_replace('mod.warn', 'mod.none', $raw));
        $tampered = $reloaded->verify();
        $this->assertFalse($tampered['ok']);
    }

    public function testRefusesSymlinkIdentityFailSoft(): void
    {
        $real = $this->tmpDir . DIRECTORY_SEPARATOR . 'real.json';
        $link = $this->tmpDir . DIRECTORY_SEPARATOR . 'link.json';
        file_put_contents($real, '{}');
        if (! @symlink($real, $link)) {
            $this->markTestSkipped('Symlinks are not supported in this environment.');
        }

        $trail = MeshAuditTrail::create($this->tmpDir . DIRECTORY_SEPARATOR . 'audit.jsonl', $link);
        $this->assertFalse($trail->isAvailable());
        $this->assertNull($trail->record('1', 'op', 'control', 'ok'));
        $this->assertFalse($trail->verify()['ok']);
    }

    public function testVerifyFailsIfLogPathIsReplacedByDirectory(): void
    {
        $logPath = $this->tmpDir . DIRECTORY_SEPARATOR . 'audit-dir.jsonl';
        $idPath = $this->tmpDir . DIRECTORY_SEPARATOR . 'identity-dir.json';

        $trail = MeshAuditTrail::create($logPath, $idPath);
        $this->assertTrue($trail->isAvailable());

        mkdir($logPath, 0700, true);
        $verify = $trail->verify();
        $this->assertFalse($verify['ok']);
        $this->assertStringContainsString('directory', (string) ($verify['error'] ?? ''));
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
