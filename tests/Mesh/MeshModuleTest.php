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
use Tutelar\Mesh\MeshConfig;
use Tutelar\Mesh\MeshRuntime;
use Tutelar\Mesh\RigmeshBridge;
use Tutelar\Modules\MeshModule;

/**
 * @covers \Tutelar\Modules\MeshModule
 * @covers \Tutelar\Mesh\MeshRuntime
 */
final class MeshModuleTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tutelar-mesh-mod-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tmpDir);
    }

    public function testAuthorizationMatrixAndOwnerOnlyGates(): void
    {
        $runtime = MeshRuntime::create(
            config: new MeshConfig(enabled: true, stateDir: '', ramMb: 16, peerId: 'mod-test'),
            baseDir: $this->tmpDir,
            ownerId: '999',
        );
        $module = new MeshModule($runtime);

        // Plain member denied everywhere.
        $this->assertFalse($module->authorize('status', null, false, '111', true, false)['allowed']);
        $this->assertFalse($module->authorize('backup', null, false, '111', true, false)['allowed']);

        // Manager allowed read-only in guilds, denied owner-only mutations and DMs.
        $this->assertTrue($module->authorize('status', null, false, '222', true, true)['allowed']);
        $this->assertTrue($module->authorize('job', 'status', false, '222', true, true)['allowed']);
        $this->assertTrue($module->authorize('job', 'logs', false, '222', true, true)['allowed']);
        $this->assertTrue($module->authorize('shards', null, false, '222', true, true)['allowed']);
        $this->assertFalse($module->authorize('backup', null, false, '222', true, true)['allowed']);
        $this->assertFalse($module->authorize('shards', null, true, '222', true, true)['allowed']);
        $this->assertFalse($module->authorize('job', 'submit', false, '222', true, true)['allowed']);
        $this->assertFalse($module->authorize('job', 'cancel', false, '222', true, true)['allowed']);
        $this->assertFalse($module->authorize('status', null, false, '222', false, true)['allowed']);

        // Configured OWNER_ID allowed everywhere including DMs.
        $this->assertTrue($module->authorize('status', null, false, '999', false, false)['allowed']);
        $this->assertTrue($module->authorize('backup', null, false, '999', false, false)['allowed']);
        $this->assertTrue($module->authorize('shards', null, true, '999', true, false)['allowed']);
        $this->assertTrue($module->authorize('job', 'submit', false, '999', true, false)['allowed']);
        $this->assertTrue($module->authorize('job', 'cancel', false, '999', true, false)['allowed']);

        $runtime->shutdown();
    }

    public function testSelfTestOfflineIpcAndMockOnlineAndFormatters(): void
    {
        $offlineRuntime = MeshRuntime::create(
            config: new MeshConfig(enabled: true, stateDir: $this->tmpDir . DIRECTORY_SEPARATOR . 'missing', ramMb: 16, peerId: 'offline-test'),
            baseDir: $this->tmpDir . DIRECTORY_SEPARATOR . 'off',
            ownerId: '999',
        );
        $offlineReport = null;
        $offlineRuntime->runSelfTest()->then(static function (array $r) use (&$offlineReport): void {
            $offlineReport = $r;
        });

        $this->assertIsArray($offlineReport);
        $this->assertTrue($offlineReport['ok']);
        $this->assertSame('pass_offline_ipc', $offlineReport['overall']);
        $this->assertSame('pass', $offlineReport['checks']['ram_cache']['status']);
        $this->assertSame('pass', $offlineReport['checks']['signed_audit']['status']);
        $this->assertSame('pass', $offlineReport['checks']['shard_coordinator']['status']);
        $this->assertSame('pass', $offlineReport['checks']['voice_offload']['status']);
        $this->assertSame('pass', $offlineReport['checks']['storage_checkpoint']['status']);
        $this->assertSame('offline', $offlineReport['checks']['local_node_ipc']['status']);

        $formatted = MeshModule::formatSelfTestReport($offlineReport);
        $this->assertSame('Rigmesh self-test', $formatted['title']);
        $this->assertCount(6, $formatted['fields']);

        $cacheFields = MeshModule::formatCacheStats($offlineRuntime->cacheFactory()->stats());
        $this->assertCount(6, $cacheFields);
        $offlineRuntime->shutdown();

        $mockBridge = new RigmeshBridge('', 1.0, null, static fn (string $op): array => [
            'ok' => true,
            'peer_id' => 'mock-daemon-peer',
            'os_env' => 'linux-native',
            'network_exposed' => false,
            'provenance' => 'simulated',
        ]);
        $onlineRuntime = MeshRuntime::create(
            config: new MeshConfig(enabled: true, stateDir: '', ramMb: 16, peerId: 'online-test'),
            baseDir: $this->tmpDir . DIRECTORY_SEPARATOR . 'on',
            ownerId: '999',
            bridgeOverride: $mockBridge,
        );
        $onlineReport = null;
        $onlineRuntime->runSelfTest()->then(static function (array $r) use (&$onlineReport): void {
            $onlineReport = $r;
        });
        $this->assertTrue($onlineReport['ok']);
        $this->assertSame('pass', $onlineReport['overall']);
        $this->assertSame('pass', $onlineReport['checks']['local_node_ipc']['status']);
        $this->assertSame('mock-daemon-peer', $onlineReport['checks']['local_node_ipc']['peer_id']);
        $onlineRuntime->shutdown();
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
