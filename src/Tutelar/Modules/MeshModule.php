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

namespace Tutelar\Modules;

use Discord\Builders\CommandBuilder;
use Discord\Parts\Embed\Embed;
use Discord\Parts\Guild\Guild;
use Discord\Parts\Interactions\Command\Choice;
use Discord\Parts\Interactions\Command\Command;
use Discord\Parts\Interactions\Command\Option;
use Discord\Parts\Interactions\Interaction;
use Discord\Parts\OAuth\Application;
use Discord\Repository\Interaction\GlobalCommandRepository;
use React\Promise\PromiseInterface;
use Tutelar\Mesh\MeshRuntime;
use Tutelar\Mesh\RigmeshBridge;
use Tutelar\Moderation\CaseBook;
use Tutelar\Support\Permissions;
use Tutelar\Support\Text;
use Tutelar\Tutelar;
use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

use function React\Promise\all;

/**
 * `/mesh` — live operator surface and self-test suite for Tutelar's Rigmesh integration.
 *
 * Read-only diagnostics are gated on Manage Server (or configured owner). State-mutating
 * operations (`backup`, `shards restart_plan`, `job submit/cancel`) are strictly gated
 * on `AuthorizationGate` (owner-only via `OWNER_ID`).
 */
final class MeshModule implements Module
{
    private const int COLOR_OK = 0x57F287;
    private const int COLOR_WARN = 0xFEE75C;
    private const int COLOR_ERR = 0xED4245;
    private const int HEARTBEAT_SECONDS = 60;

    private ?float $lastLatencyMs = null;

    public function __construct(
        private readonly MeshRuntime $runtime,
        private readonly ?CaseBook $caseBook = null,
    ) {}

    public function name(): string
    {
        return 'mesh';
    }

    public function runtime(): MeshRuntime
    {
        return $this->runtime;
    }

    public function boot(Tutelar $bot): void
    {
        $bot->application->commands->freshen()->then(fn (GlobalCommandRepository $repo) => $this->define($bot, $repo));
        $bot->listenCommand('mesh', fn (Interaction $i) => $this->route($bot, $i));

        $this->runtime->registerLocalShard(count($bot->guilds), $this->lastLatencyMs, 'ready');

        $bot->on('heartbeat-ack', function (mixed $time) use ($bot): void {
            if (is_int($time) || is_float($time)) {
                $ms = (float) $time;
                if (is_finite($ms) && $ms >= 0.0) {
                    $this->lastLatencyMs = round($ms, 2);
                }
            }
            $this->runtime->heartbeatLocalShard(count($bot->guilds), $this->lastLatencyMs, 'ready');
        });

        $bot->getLoop()->addPeriodicTimer(self::HEARTBEAT_SECONDS, function () use ($bot): void {
            $this->runtime->heartbeatLocalShard(count($bot->guilds), $this->lastLatencyMs, 'ready');
        });
    }

    /**
     * Pure authorization check for `/mesh` subcommands (unit-testable without a gateway).
     *
     * @return array{allowed: bool, reason?: string}
     */
    public function authorize(string $sub, ?string $jobAction, bool $restartPlan, string $userId, bool $isGuild, bool $isManager): array
    {
        $ownerOnlyScope = match (true) {
            $sub === 'backup' => CapabilityScope::StorageWrite,
            $sub === 'shards' && $restartPlan => CapabilityScope::Control,
            $sub === 'job' && $jobAction === 'submit' => CapabilityScope::Compute,
            $sub === 'job' && $jobAction === 'cancel' => CapabilityScope::Control,
            default => null,
        };

        if ($ownerOnlyScope !== null) {
            if ($this->runtime->isOwnerAuthorized($userId, $ownerOnlyScope)) {
                return ['allowed' => true];
            }

            return ['allowed' => false, 'reason' => 'This action is restricted to the configured bot owner (`OWNER_ID`).'];
        }

        if ($this->runtime->isOwnerAuthorized($userId, CapabilityScope::Observe)) {
            return ['allowed' => true];
        }

        if ($isGuild && $isManager) {
            return ['allowed' => true];
        }

        return [
            'allowed' => false,
            'reason' => $isGuild
                ? 'You need **Manage Server** (or be the configured `OWNER_ID`) to inspect Rigmesh.'
                : 'DM access to `/mesh` is restricted to the configured `OWNER_ID`.',
        ];
    }

    /**
     * Format a self-test report array into `[title, color, fields]` for Discord embeds.
     *
     * @param array<string, mixed> $report
     * @return array{title: string, color: int, description: string, fields: list<array{0: string, 1: string, 2: bool}>}
     */
    public static function formatSelfTestReport(array $report): array
    {
        $overall = (string) ($report['overall'] ?? 'fail');
        $color = match ($overall) {
            'pass' => self::COLOR_OK,
            'pass_offline_ipc' => self::COLOR_WARN,
            default => self::COLOR_ERR,
        };

        $description = match ($overall) {
            'pass' => 'All Rigmesh subsystems and local daemon IPC passed.',
            'pass_offline_ipc' => 'All in-process Rigmesh subsystems passed; local Rigmesh daemon IPC is currently offline.',
            default => 'One or more Rigmesh subsystem checks failed.',
        };

        $fields = [];
        $checks = is_array($report['checks'] ?? null) ? $report['checks'] : [];
        foreach ($checks as $name => $check) {
            if (! is_array($check)) {
                continue;
            }
            $status = strtoupper((string) ($check['status'] ?? 'unknown'));
            $prov = (string) ($check['provenance'] ?? 'untested');
            $badge = match ($status) {
                'PASS' => '✅',
                'OFFLINE', 'UNTESTED' => '🟡',
                default => '❌',
            };
            $lines = ["{$badge} **{$status}** (`{$prov}`)"];
            if (isset($check['mode']) && is_string($check['mode'])) {
                $lines[] = 'mode: `' . $check['mode'] . '`';
            }
            if (isset($check['entries_verified'])) {
                $lines[] = 'entries: `' . (int) $check['entries_verified'] . '`';
            }
            if (isset($check['secrets_excluded'])) {
                $lines[] = 'secrets excluded: `' . ($check['secrets_excluded'] ? 'yes' : 'no') . '`';
            }
            if (isset($check['peer_id']) && is_string($check['peer_id'])) {
                $lines[] = 'peer: `' . PrivacySanitizer::sanitizeString($check['peer_id']) . '`';
            }
            if (isset($check['error']) && is_string($check['error']) && $check['error'] !== '') {
                $lines[] = PrivacySanitizer::sanitizeString($check['error']);
            }
            $fields[] = Text::field((string) $name, implode("\n", $lines), true);
        }

        return [
            'title' => 'Rigmesh self-test',
            'color' => $color,
            'description' => $description,
            'fields' => $fields,
        ];
    }

    /**
     * Format a RAM cache stats map into `[name, value, inline]` fields.
     *
     * @param array<string, mixed> $stats
     * @return list<array{0: string, 1: string, 2: bool}>
     */
    public static function formatCacheStats(array $stats): array
    {
        $capMb = round(((int) ($stats['capacity_bytes'] ?? 0)) / 1048576, 1);
        $usedMb = round(((int) ($stats['used_bytes'] ?? 0)) / 1048576, 2);

        return [
            Text::field('Capacity', "{$usedMb} / {$capMb} MiB", true),
            Text::field('Pages / Regions', (int) ($stats['page_count'] ?? 0) . ' / ' . (int) ($stats['region_count'] ?? 0), true),
            Text::field('Encrypted Spill', ! empty($stats['spill_enabled']) ? 'enabled' : 'disabled', true),
            Text::field('Compression', 'PageCodec deflate-1; DiscordPHP compress=' . (! empty($stats['discord_compress_flag']) ? 'true' : 'false'), true),
            Text::field('Host Pressure', ! empty($stats['under_pressure']) ? 'HIGH' : 'normal (' . ($stats['free_host_ram_percent'] ?? 0) . '% free)', true),
            Text::field('Provenance', '`' . (string) ($stats['provenance'] ?? 'untested') . '`', true),
        ];
    }

    private function define(Tutelar $bot, GlobalCommandRepository $repo): void
    {
        if ($repo->get('name', 'mesh') !== null) {
            return;
        }

        $sub = static fn (string $name, string $desc): Option => (new Option($bot))
            ->setType(Option::SUB_COMMAND)
            ->setName($name)
            ->setDescription($desc);
        $opt = static fn (string $name, string $desc, int $type, bool $required = false): Option => (new Option($bot))
            ->setType($type)
            ->setName($name)
            ->setDescription($desc)
            ->setRequired($required);

        $jobAction = $opt('action', 'Job operation.', Option::STRING, true);
        foreach (['status', 'logs', 'submit', 'cancel'] as $act) {
            $jobAction->addChoice((new Choice($bot))->setName($act)->setValue($act));
        }

        CommandBuilder::new()
            ->setType(Command::CHAT_INPUT)
            ->setName('mesh')
            ->setDescription('Inspect and self-test Rigmesh RAM cache, audit log, backups, shards, and local IPC.')
            ->setContext([Interaction::CONTEXT_TYPE_GUILD, Interaction::CONTEXT_TYPE_BOT_DM])
            ->addIntegrationType(Application::INTEGRATION_TYPE_GUILD_INSTALL)
            ->addIntegrationType(Application::INTEGRATION_TYPE_USER_INSTALL)
            ->addOption($sub('status', 'Show local Rigmesh daemon, RAM cache, audit, and shard status.'))
            ->addOption($sub('metrics', 'Show live host metrics from the local Rigmesh daemon.')
                ->addOption($opt('peer', 'Optional peer id filter.', Option::STRING)))
            ->addOption($sub('peers', 'Show known Rigmesh peer status.'))
            ->addOption($sub('cache', 'Show rigmesh-ram VirtualRamPool stats and pressure status.'))
            ->addOption($sub('shards', 'Show registered shard coordinator stats (restart_plan is owner-only).')
                ->addOption($opt('restart_plan', 'Generate an advisory rolling restart plan (owner-only).', Option::BOOLEAN)))
            ->addOption($sub('audit', 'Verify the Ed25519-signed SHA-256 hash-chained audit trail.'))
            ->addOption($sub('backup', 'Run an allowlisted chunk-verified backup of Tutelar state (owner-only).'))
            ->addOption($sub('job', 'Query or control Rigmesh daemon jobs (submit/cancel owner-only).')
                ->addOption($jobAction)
                ->addOption($opt('job_id', 'Job identifier (for status/logs/cancel).', Option::STRING))
                ->addOption($opt('workload_id', 'Workload identifier (for submit).', Option::STRING))
                ->addOption($opt('params_json', 'Optional JSON object of workload params (for submit).', Option::STRING)))
            ->addOption($sub('selftest', 'Run end-to-end Rigmesh subsystem self-tests.'))
            ->create($repo)
            ->save('mesh command');
    }

    private function route(Tutelar $bot, Interaction $interaction): PromiseInterface
    {
        $sub = $interaction->data->options?->first();
        $name = (string) ($sub?->name ?? 'status');
        $arg = static fn (string $k, mixed $default = null): mixed => $sub?->options?->get('name', $k)?->value ?? $default;

        $jobAction = $name === 'job' ? (string) $arg('action', 'status') : null;
        $restartPlan = $name === 'shards' && (bool) $arg('restart_plan', false);
        $userId = (string) ($interaction->user->id ?? '');
        $isGuild = $interaction->guild instanceof Guild;
        $isManager = $isGuild && Permissions::forInteraction(Permissions::MANAGER, $interaction);

        $auth = $this->authorize($name, $jobAction, $restartPlan, $userId, $isGuild, $isManager);
        if (! $auth['allowed']) {
            $this->runtime->auditTrail()->record($userId, 'mesh.' . $name, 'control', 'denied');

            return $interaction->respondWithMessage(
                Tutelar::reply(false)->setContent($auth['reason'] ?? 'Not authorized.'),
                true,
            );
        }

        return $interaction->acknowledgeWithResponse(true)->then(fn () => match ($name) {
            'status' => $this->handleStatus($bot, $interaction),
            'metrics' => $this->handleMetrics($bot, $interaction, $arg('peer') !== null ? (string) $arg('peer') : null),
            'peers' => $this->handlePeers($bot, $interaction),
            'cache' => $this->handleCache($bot, $interaction),
            'shards' => $this->handleShards($bot, $interaction, $restartPlan, $userId),
            'audit' => $this->handleAudit($bot, $interaction),
            'backup' => $this->handleBackup($bot, $interaction, $userId),
            'job' => $this->handleJob(
                $bot,
                $interaction,
                (string) $jobAction,
                $arg('job_id') !== null ? (string) $arg('job_id') : null,
                $arg('workload_id') !== null ? (string) $arg('workload_id') : null,
                $arg('params_json') !== null ? (string) $arg('params_json') : null,
                $userId,
            ),
            'selftest' => $this->handleSelfTest($bot, $interaction, $userId),
            default => $interaction->updateOriginalResponse(Tutelar::reply(false)->setContent('Unknown `/mesh` sub-command.')),
        });
    }

    private function handleStatus(Tutelar $bot, Interaction $interaction): PromiseInterface
    {
        return all([
            'node' => $this->runtime->bridge()->status(),
        ])->then(function (array $res) use ($bot, $interaction): PromiseInterface {
            $node = $res['node'];
            $cache = $this->runtime->cacheFactory()?->stats();
            $audit = $this->runtime->auditTrail()->summary();
            $shardStats = $this->runtime->shardCoordinator()->aggregateStats();

            $online = ($node['ok'] ?? false) === true;
            $embed = (new Embed($bot))
                ->setColor($online ? self::COLOR_OK : self::COLOR_WARN)
                ->setTitle('Rigmesh status')
                ->setTimestamp()
                ->addFieldValues(...Text::field(
                    'Local Daemon IPC',
                    $online
                        ? '🟢 online · peer `' . PrivacySanitizer::sanitizeString((string) ($node['peer_id'] ?? '?')) . '` · OS `' . PrivacySanitizer::sanitizeString((string) ($node['os_env'] ?? '?')) . '`'
                        : '🟡 offline · ' . PrivacySanitizer::sanitizeString((string) ($node['error'] ?? 'daemon unreachable')),
                    false,
                ))
                ->addFieldValues(...Text::field(
                    'RAM Cache',
                    $cache !== null
                        ? sprintf('%.2f / %.1f MiB · spill=%s', ((int) $cache['used_bytes']) / 1048576, ((int) $cache['capacity_bytes']) / 1048576, $cache['spill_enabled'] ? 'on' : 'off')
                        : 'disabled',
                    true,
                ))
                ->addFieldValues(...Text::field(
                    'Signed Audit',
                    ($audit['ok'] ? '✅ ' : '❌ ') . $audit['entries_verified'] . ' entries · head `' . $audit['head_hash_short'] . '`',
                    true,
                ))
                ->addFieldValues(...Text::field(
                    'Shards',
                    $shardStats['active_shards'] . '/' . $shardStats['total_shards'] . ' active · guilds=' . $shardStats['total_guilds'],
                    true,
                ));

            return $interaction->updateOriginalResponse(Tutelar::reply(false)->addEmbed($embed));
        });
    }

    private function handleMetrics(Tutelar $bot, Interaction $interaction, ?string $peer): PromiseInterface
    {
        return $this->runtime->bridge()->metrics($peer)->then(function (array $res) use ($bot, $interaction): PromiseInterface {
            $embed = $this->jsonEmbed($bot, 'Rigmesh host metrics', $res);

            return $interaction->updateOriginalResponse(Tutelar::reply(false)->addEmbed($embed));
        });
    }

    private function handlePeers(Tutelar $bot, Interaction $interaction): PromiseInterface
    {
        return $this->runtime->bridge()->peers()->then(function (array $res) use ($bot, $interaction): PromiseInterface {
            $embed = $this->jsonEmbed($bot, 'Rigmesh peers', $res);

            return $interaction->updateOriginalResponse(Tutelar::reply(false)->addEmbed($embed));
        });
    }

    private function handleCache(Tutelar $bot, Interaction $interaction): PromiseInterface
    {
        $factory = $this->runtime->cacheFactory();
        if ($factory === null) {
            return $interaction->updateOriginalResponse(Tutelar::reply(false)->setContent('Rigmesh RAM cache is disabled.'));
        }

        $embed = (new Embed($bot))
            ->setColor(self::COLOR_OK)
            ->setTitle('Rigmesh RAM cache')
            ->setTimestamp();
        foreach (self::formatCacheStats($factory->stats()) as $field) {
            $embed->addFieldValues(...$field);
        }

        return $interaction->updateOriginalResponse(Tutelar::reply(false)->addEmbed($embed));
    }

    private function handleShards(Tutelar $bot, Interaction $interaction, bool $restartPlan, string $userId): PromiseInterface
    {
        $coord = $this->runtime->shardCoordinator();
        $payload = [
            'stats' => $coord->aggregateStats(),
            'shards' => $coord->shards(),
        ];
        if ($restartPlan) {
            $payload['restart_plan'] = $coord->requestRollingRestart(['max_concurrent' => 1, 'reason' => 'discord_mesh_command']);
            $this->runtime->auditTrail()->record($userId, 'mesh.shards.restart_plan', 'control', 'ok', [
                'plan_id' => $payload['restart_plan']['plan_id'] ?? '',
            ]);
        }

        return $interaction->updateOriginalResponse(Tutelar::reply(false)->addEmbed($this->jsonEmbed($bot, 'Rigmesh shard coordinator', $payload)));
    }

    private function handleAudit(Tutelar $bot, Interaction $interaction): PromiseInterface
    {
        $summary = $this->runtime->auditTrail()->summary();
        $embed = (new Embed($bot))
            ->setColor(! empty($summary['ok']) ? self::COLOR_OK : self::COLOR_ERR)
            ->setTitle('Rigmesh signed audit trail')
            ->setTimestamp()
            ->addFieldValues(...Text::field('Integrity', ! empty($summary['ok']) ? '✅ verified' : '❌ failed', true))
            ->addFieldValues(...Text::field('Entries Verified', (string) ($summary['entries_verified'] ?? 0), true))
            ->addFieldValues(...Text::field('Head Hash', '`' . (string) ($summary['head_hash_short'] ?? '') . '`', true))
            ->addFieldValues(...Text::field('Signer Peer ID', '`' . (string) ($summary['signer_peer_id'] ?? 'unavailable') . '`', true))
            ->addFieldValues(...Text::field('Provenance', '`' . (string) ($summary['provenance'] ?? 'measured') . '`', true));

        if (! empty($summary['error'])) {
            $embed->addFieldValues(...Text::field('Error', PrivacySanitizer::sanitizeString((string) $summary['error']), false));
        }

        return $interaction->updateOriginalResponse(Tutelar::reply(false)->addEmbed($embed));
    }

    private function handleBackup(Tutelar $bot, Interaction $interaction, string $userId): PromiseInterface
    {
        $bot->getStore()->flush();
        $this->caseBook?->flush();
        $result = $this->runtime->runBackup();
        $ok = ($result['ok'] ?? false) === true;
        $this->runtime->auditTrail()->record($userId, 'mesh.backup', 'storage_write', $ok ? 'ok' : 'error', [
            'checkpoint_id' => (string) ($result['checkpoint_id'] ?? ''),
            'files_count' => (int) ($result['files_count'] ?? 0),
        ]);

        return $interaction->updateOriginalResponse(Tutelar::reply(false)->addEmbed($this->jsonEmbed($bot, 'Rigmesh state backup', $result)));
    }

    private function handleJob(
        Tutelar $bot,
        Interaction $interaction,
        string $action,
        ?string $jobId,
        ?string $workloadId,
        ?string $paramsJson,
        string $userId,
    ): PromiseInterface {
        $bridge = $this->runtime->bridge();

        $promise = match ($action) {
            'status' => $bridge->jobStatus($jobId),
            'logs' => $jobId !== null && $jobId !== ''
                ? $bridge->jobLogs($jobId)
                : null,
            'cancel' => $jobId !== null && $jobId !== ''
                ? $bridge->jobCancel($jobId)
                : null,
            'submit' => $this->submitJob($bridge, $workloadId, $paramsJson),
            default => null,
        };

        if ($promise === null) {
            $hint = match ($action) {
                'logs', 'cancel' => 'Provide `job_id` for `/mesh job action:' . $action . '`.',
                'submit' => 'Provide `workload_id` (and optional valid JSON object `params_json`) for `/mesh job action:submit`.',
                default => 'Unknown job action.',
            };

            return $interaction->updateOriginalResponse(Tutelar::reply(false)->setContent($hint));
        }

        return $promise->then(function (array $res) use ($bot, $interaction, $action, $userId): PromiseInterface {
            if ($action === 'submit' || $action === 'cancel') {
                $this->runtime->auditTrail()->record($userId, 'mesh.job.' . $action, $action === 'submit' ? 'compute' : 'control', ($res['ok'] ?? false) ? 'ok' : 'error');
            }

            return $interaction->updateOriginalResponse(Tutelar::reply(false)->addEmbed($this->jsonEmbed($bot, 'Rigmesh job ' . $action, $res)));
        });
    }

    private function submitJob(RigmeshBridge $bridge, ?string $workloadId, ?string $paramsJson): ?PromiseInterface
    {
        if ($workloadId === null || trim($workloadId) === '') {
            return null;
        }
        $params = [];
        if ($paramsJson !== null && trim($paramsJson) !== '') {
            $decoded = json_decode($paramsJson, true);
            if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
                return null;
            }
            $params = $decoded;
        }

        return $bridge->jobSubmit(trim($workloadId), $params);
    }

    private function handleSelfTest(Tutelar $bot, Interaction $interaction, string $userId): PromiseInterface
    {
        return $this->runtime->runSelfTest()->then(function (array $report) use ($bot, $interaction, $userId): PromiseInterface {
            $this->runtime->auditTrail()->record($userId, 'mesh.selftest.command', 'observe', ($report['ok'] ?? false) ? 'ok' : 'error', [
                'overall' => (string) ($report['overall'] ?? 'unknown'),
            ]);

            $formatted = self::formatSelfTestReport($report);
            $embed = (new Embed($bot))
                ->setColor($formatted['color'])
                ->setTitle($formatted['title'])
                ->setDescription($formatted['description'])
                ->setTimestamp();
            foreach ($formatted['fields'] as $field) {
                $embed->addFieldValues(...$field);
            }

            return $interaction->updateOriginalResponse(Tutelar::reply(false)->addEmbed($embed));
        });
    }

    /** @param array<string, mixed> $data */
    private function jsonEmbed(Tutelar $bot, string $title, array $data): Embed
    {
        $ok = ($data['ok'] ?? true) === true && empty($data['error']);
        $offline = ! empty($data['offline']);
        $color = $ok ? self::COLOR_OK : ($offline ? self::COLOR_WARN : self::COLOR_ERR);
        $safe = PrivacySanitizer::sanitizeArray($data);
        $json = json_encode($safe, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}';

        return (new Embed($bot))
            ->setColor($color)
            ->setTitle($title)
            ->setDescription("```json\n" . Text::clip($json, 3900) . "\n```")
            ->setTimestamp();
    }
}
