# DiscordPHP-Tutelar

A clean-room rebuild of the **Tutelar** community-management bot on
[DiscordPHP](https://github.com/discord-php/DiscordPHP) `dev-master`, replacing
the legacy procedural bot (one 600-line class + a bag of closure "variable
functions") with a small, typed, testable core.

The design follows the [`discord-php-extension`](https://github.com/discord-php/DiscordPHP/tree/master/.github/skills)
and `discord-php-bot-security` skills, and borrows patterns from the sibling
projects **DiscordPHP-MTG**, **-NHA** and **-Sabacc**: config-is-data, a JSON
state store with atomic writes, secrets only from the environment, and a
`MessageCommandClient` subclass that boots a list of feature **modules** once the
gateway is ready.

## What changed from the legacy bot

| Legacy | Now |
| --- | --- |
| `token.php` / `secret.php` / inline `$options` array | [`Config`](src/Tutelar/Config.php) from `config.json`, token from `$TOKEN` only |
| `VarSave()` / `VarLoad()` global array | [`Store`](src/Tutelar/Store.php) — JSON, atomic temp-file+rename, stale-`.tmp` sweep |
| `perm_check()` closure | [`Permissions`](src/Tutelar/Support/Permissions.php) — typed, with a pure `anyGranted()` core |
| `status_changer_random` + `status.txt` | [`PresenceRotator`](src/Tutelar/Modules/PresenceRotator.php) module, list in `config.json` |
| eight near-identical `log_functions.php` handlers | one [`EventLogger`](src/Tutelar/Modules/EventLogger.php) module |
| slash `invite` / `whois` closures | [`SlashCommands`](src/Tutelar/Modules/SlashCommands.php) module, user- **and** guild-installable |
| — (no way to see a raw member) | `/member json [user]` + the **Member JSON** right-click entry ([`MemberJson`](src/Tutelar/Modules/MemberJson.php)) — the member object as JSON, attached as a file when it outgrows a message |
| **custom reaction-role engine** | **removed** — see below |

### Reaction roles → Discord's native community features

The legacy bot maintained its own message-reaction → role-grant maps. Discord
now ships this as a first-class feature: **Server Settings → Onboarding** and the
**Channels & Roles** tab give members a supported, accessible role/channel
picker with none of the reaction-listener fragility (lost reactions on restart,
missing `GUILD_MEMBERS`, emoji-key drift, audit-log noise).

Tutelar therefore does **not** reimplement reaction roles. The
[`Onboarding`](src/Tutelar/Modules/Onboarding.php) module is a thin management
surface over the real thing:

- `/onboarding view` — audit the live flow: every prompt, what roles/channels
  each option grants, the auto-opt-in channels, enabled state. Read-only.
- `/onboarding enable` · `/onboarding disable` — flip onboarding on/off.

Both are gated on **Manage Server**; the writes additionally need the bot to
hold **Manage Server + Manage Roles**. Actual prompt/option editing stays in
Discord's own UI, which is the point.

## Server applications

When a server runs a member-verification form, Discord sends a **join request**
for every submission. The
[`Applications`](src/Tutelar/Modules/Applications.php) module turns that into
something a staff team can act on:

- a card in the `log` channel that **pings whoever the server nominated**, with
  the applicant, their account age, every question and answer, and **Approve** /
  **Deny** buttons (Deny takes an optional reason, shown to the applicant);
- a configurable ping target — `/applications notify` opens a Discord
  [mentionable select](https://docs.discord.com/developers/components/reference#mentionable-select),
  so any mix of members and roles (up to 10) can be the ones pinged; pick none
  and it falls back to the server owner, which is the default. The card's
  `allowed_mentions` names exactly those ids, so a role pings even when it is
  not "mentionable" (given **Mention @everyone, @here and All Roles**) and
  nothing else in the message pings at all;
- optional **auto-approval** — an application is approved without a human when
  it passes every rule: a minimum account age, every required question answered,
  and no moderation cases in this server. Whatever held an application back is
  listed on its card.

Rules are per-guild and edited from Discord with `/applications` (Manage
Server); auto-approval is **off** until someone turns it on:

```
/applications view
/applications notify
/applications rules auto:true min_account_age:30 require_answers:true clean_record:true
```

Discord only sends join-request events to a bot holding **Kick Members**, which
is also what approving one takes — without it the module is simply inert.

## Module architecture

```
Tutelar (MessageCommandClient)
  ├─ Config   (readonly, from config.json + env)
  ├─ Store    (runtime per-guild overrides + module scratch)
  └─ modules: [ PresenceRotator, SlashCommands, Onboarding, Applications, MemberJson, Moderation, Tickets, ModPanel, EventLogger, … ]
```

A module is anything implementing [`Module`](src/Tutelar/Modules/Module.php)
(`name()` + `boot(Tutelar $bot)`). `Tutelar` boots them in registration order
after **both** `init` and `application-init` have fired, so `$bot->application`
and the guild cache are already populated. A module that throws in `boot()` is
logged and skipped rather than taking the process down.

Add one in `bot.php`:

```php
$bot->addModule(new PresenceRotator())
    ->addModule(new SlashCommands())
    ->addModule(new Onboarding())
    ->addModule(new Moderation(new CaseBook($baseDir . '/var/moderation.json')))
    ->addModule(new EventLogger());
```

### Moderation

Everything a bot-run server needs that Discord's own UI doesn't give a bot —
using only the API. One `/mod` command, guild-only, gated on a moderator
permission (`kick` / `ban` / `timeout` / `manage server`) **and** a role
hierarchy check (you can't action yourself, a bot, the owner, or anyone whose
top role isn't below yours).

| Discord gives you | Tutelar adds |
| --- | --- |
| kick / ban / unban / timeout | …and a numbered **case** for each, posted to `modlog` |
| a 90-day, unqueryable audit log | `/mod case <n>`, `/mod modlogs @user`, `/mod reason <n>` — a durable case book in `var/moderation.json` |
| — (no warning concept) | `/mod warn`, `/mod warnings`, `/mod delwarn`, with **escalation**: 3 → 1h timeout, 5 → 1d, 7 → kick, 10 → ban. The panel's **History** button lists the cases with a **Delete** button on each, so voiding one never needs its number |
| — (no scheduled unban) | `/mod ban … duration:7d` and a 30-second sweep that lifts it and closes the case |
| — (no private notes) | `/mod note @user text` |
| bulk delete (all-or-nothing, ≤100, <14 days) | `/mod purge count [user] [contains] [bots]` — filtered client-side, old messages skipped |
| manual permission-overwrite editing | `/mod lock` / `/mod unlock` — records and restores the prior `send_messages` state |
| slowmode in channel settings | `/mod slowmode <seconds>` |
| a "report" that goes to Discord Trust & Safety | a **Report to mods** message command that opens a private **ticket channel** for *this server's* mod team |
| — (no ticketing) | `/ticket [user] [reason]` and the report flow spin up a fresh channel at the server root — no category, visible only to roles with a moderator permission. Buttons: **Close** / **Warn user** / **Add user**. Every step is logged; **Close** files the full transcript to `modlog` as a `.txt` and deletes the channel. |

Set `guilds.<id>.channels.modlog` in `config.json` (it falls back to `log`).

## Rigmesh integration

Tutelar integrates the Rigmesh stack (`rigmesh-protocol`, `rigmesh-security`, `rigmesh-transport`, `rigmesh-storage`, `rigmesh-ram`, and `rigmesh-discord`) in a fail-soft container (`src/Tutelar/Mesh/`). The bot boots normally even if no local Rigmesh daemon is running.

- **Zero-Redis RAM cache** (`MeshCacheFactory`): backs DiscordPHP's `CacheConfig` with `VirtualRamPool`, `LocalRamSlab`, `MemoryPressureMonitor`, and optional XChaCha20-Poly1305 `EncryptedSpillStore` (`compress: false` to avoid double compression).
- **Ed25519 signed audit trail** (`MeshAuditTrail`): persists an atomic `0600` bot identity (`var/rigmesh-identity.json`) and hash-chained JSONL receipts (`var/rigmesh-audit.jsonl`) for moderation, application, onboarding, and config changes.
- **Chunk-verified state backup** (`MeshStateBackup`): allowlists **only** `state.json`, `moderation.json`, and `rigmesh-audit.jsonl` via `CheckpointSyncService` + `LocalChunkStore` with `save_complete.txt` gating (`.env`, `config.json`, and `rigmesh-identity.json` are always excluded).
- **Loopback RM01 IPC** (`RigmeshBridge`): async ReactPHP client talking strictly to `127.0.0.1` via `<stateDir>/ipc.json` (`rigmesh.ipc.v1`) and sibling `ipc-token` (refuses symlinks, never logs tokens).
- **Shard coordinator & voice offload** (`MeshRuntime`): registers and heartbeats the local shard in `RigmeshShardCoordinator`, keeps `MeshVoiceOffloadBridge` ready (disabled while `disableVoiceClient` is `true`), and gates owner-only ops via `AuthorizationGate`.

`/mesh` slash commands (Manage Server or `OWNER_ID`; `backup`, `shards restart_plan`, and `job submit/cancel` are strictly owner-only):

```text
/mesh status
/mesh metrics [peer]
/mesh peers
/mesh cache
/mesh shards [restart_plan:true]
/mesh audit
/mesh backup
/mesh job action:<status|logs|submit|cancel> [job_id] [workload_id] [params_json]
/mesh selftest
```

Standalone offline/loopback CLI self-test (no Discord token required):

```bash
php bin/rigmesh-selftest.php
php bin/rigmesh-selftest.php --state-dir /path/to/rigmesh-state --json
```

## Setup

Requires **PHP 8.6+** (with `ext-sodium` and `ext-zlib`) and the sibling `../DiscordPHP`, `../DiscordPHP-Http`, and `../DiscordPHP-EventLogger` checkouts (wired as Composer path repos).

> **Note:** `phpacker.json` currently targets `"php": "8.4"`. Standalone PHPacker binary packaging will need updating once PHPacker PHP 8.6 builds are configured.

```bash
cp env.example .env          # then edit
COMPOSER_ROOT_VERSION=dev-main composer update
php bot.php
```

`.env` / environment:

| var | meaning |
| --- | --- |
| `TOKEN` | **required** — bot token |
| `OWNER_ID` | owner Discord id (unlocks owner-only commands, including `/mesh backup`, `restart_plan`, `job submit/cancel`) |
| `TUTELAR_CONFIG` | config file path (default `config.json`) |
| `TUTELAR_STATE_PATH` | state file path (default `var/state.json`) |
| `RIGMESH_ENABLED` | enable/disable Rigmesh integration (default `true`) |
| `RIGMESH_STATE_DIR` | local Rigmesh daemon state dir holding `ipc.json` + `ipc-token` (defaults to `%LOCALAPPDATA%\Rigmesh\state` or `~/.config/rigmesh/state`; `RIGMESH_IPC_STATE` overrides) |
| `RIGMESH_RAM_CACHE` | back DiscordPHP `CacheConfig` with `rigmesh-ram` (default `true`) |
| `RIGMESH_RAM_MB` | RAM slab size in MiB, clamped `16..4096` (default `128`) |
| `RIGMESH_SHARD_ID` / `RIGMESH_SHARD_COUNT` / `RIGMESH_PEER_ID` | shard coordinator identity |
| `RIGMESH_VOICE_OFFLOAD` | opt-in voice offload bridge (default `false`) |
| `RIGMESH_TIMEOUT_SECONDS` | loopback RM01 IPC timeout, clamped `0.2..15.0` (default `3.0`) |

`config.json` (committable — no secrets) holds `github`, the `presence` rotation
list + `presence_interval`, and per-guild `channels` / `roles` defaults keyed by
guild id (plus optional `"rigmesh": { ... }` overrides):

```jsonc
{
  "github": "https://github.com/…",
  "presence_interval": 120,
  "presence": [{ "name": "over the server", "type": 3, "state": "idle" }],
  "guilds": {
    "1234567890": { "channels": { "log": "1112223334445556667" } }
  }
}
```

`EventLogger` stays inert for a guild until `channels.log` is set here. The
`Store` (`var/state.json`) can layer runtime overrides on top of these defaults;
`/config` updates them at runtime from Discord.

**Privileged intents:** `bot.php` requests `GUILD_MEMBERS` and `MESSAGE_CONTENT`
— enable both for the application in the Discord Developer Portal, or the gateway
will refuse the connection.

## Tests

```bash
vendor/bin/phpunit
composer rigmesh:selftest
```

Pure logic and loopback-only tests — no gateway, no external network. `phpunit.xml` runs strict
(`beStrictAboutCoversAnnotation`, `failOnRisky`, `failOnWarning`); every test
method carries a `@covers`.

## Ported from the legacy bot — and still to come

Done: rotating presence, per-guild channel/role config, event logging,
`/whois` · `/invite` · `/ping` · `/member json`, native onboarding management,
join-application review with optional auto-approval, and the full `Moderation`
module (see above).

Planned as further modules (kept out of this cut deliberately):

- **Auto-moderation** — a layer over Discord AutoMod: invite-link filter, join-rate
  raid gate, new-account gate. (The legacy bot's word-list ban system lives here.)
- **SS13 integration** — `discord2ckey` verifier link, `/ckey`, the verifier
  HTTP endpoint.
- **WebAPI** — the legacy `webapi.php` surface, as a module owning its own
  `React\Http` server.
- **Twitch relay** — TwitchPHP bridge (was commented out in the legacy bot).
- **Tiered `!s` message commands** + a per-guild config command to replace the
  hand-edited templates and reach the `Store` setters at runtime.
- **MySQL/PDO layer** — only if a module actually needs relational storage; the
  JSON store covers everything so far.

## License

MIT — see [LICENSE.md](LICENSE.md). Original Tutelar bot by Valithor Obsidion /
[VZGCoders](https://github.com/VZGCoders).
