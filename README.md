# Alarm Manager

Alarm Manager is a Cacti plugin for routing alarms to notification services and scripts. It tracks alarm state, queues deliveries, and records notification results in Cacti. Source plugins such as thold and syslog submit alarms through Cacti's in-process `alarmmanager_submit` hook; Alarm Manager also captures confirmed Cacti device down and recovery states after each poller cycle.

## Versions and compatibility

This README describes the `main` source branch.

| Code | Plugin version | Minimum Cacti declared in `INFO` |
| --- | --- | --- |
| [1.0.3 release](https://github.com/Cacti/plugin_alarmmanager/releases/tag/v1.0.3) | 1.0.3 | 1.2.29 |
| [1.1 release](https://github.com/Cacti/plugin_alarmmanager/releases/tag/v1.1) | 1.1 | 1.2.29 |
| [1.0.3 release](https://github.com/Cacti/plugin_alarmmanager/releases/tag/v1.0.3) | 1.0.3 | 1.2.29 |
| [Source branch](https://github.com/Cacti/plugin_alarmmanager/blob/main/INFO) | 1.1 | 1.2.29 |

1.1 is the upcoming release; 1.0.3 was the previous release and 1.0 was the first published release. Follow the
requirements in this README before deployment.

Install this plugin in **`<cacti-root>/plugins/alarmmanager`**, using the directory
name `alarmmanager` rather than `plugin_alarmmanager`.

See [CHANGELOG.md](https://github.com/Cacti/plugin_alarmmanager/blob/main/CHANGELOG.md) for the version history.

## Features

- **Notification integrations:** REST APIs, webhooks, Cacti email, and executable scripts, with presets for Slack, Microsoft Teams Workflows, Telegram, Twilio SMS and WhatsApp, PagerDuty, and ServiceNow incidents and events.
- **Alarm rules:** Route alarms to multiple destinations using device, collector, source, severity, and other alarm filters. Notification hours, maintenance windows, acknowledgments, cooldowns, and duplicate controls help manage repeated notifications.
- **Custom messages:** Combine text with alarm and device fields, configure messages for different alarm states, and override destination templates for individual rules.
- **Queued delivery:** Independent destination queues with retries, ordered alarm processing, and configurable processing and delivery workers.
- **Dashboard and history:** View active conditions, event history, routing decisions, delivery attempts, external ticket references, and worker status. Search with filters and grouped conditions, and replay failed jobs. Each user can drag the dashboard cards into their own order, expand, enlarge, remove and add them, and choose a refresh interval.
- **Queue controls:** Inspect waiting messages, pause and resume delivery, or clear waiting deliveries with confirmation. Already claimed deliveries may finish after pausing.
- **Distributed collectors:** Each collector processes and delivers its own alarms. Configuration is managed on the main poller and distributed through Cacti's native replication; remote history returns to the main poller while local delivery continues during a main-poller outage.
- **Administration:** Encrypted credentials, configuration import/export, message previews, explicit test sends, and permission-scoped access.

## Installation

### Requirements

- Cacti 1.2.x (plugin minimum: 1.2.29).
- PHP 8.2 or later with OpenSSL; CLI workers also require `pcntl` and `posix`.
- MariaDB 10.11 or later with InnoDB. MySQL is not supported.
- PHP cURL and sockets (already required by Cacti) for HTTP integrations; destination host names are resolved and checked through the system resolver.
- Linux with `/usr/bin/setsid` for email and script delivery.

### Install and enable

1. Clone the repository into your Cacti installation, using `alarmmanager` as the plugin directory name:

   ```sh
   cd <cacti-root>/plugins
   git clone https://github.com/Cacti/plugin_alarmmanager.git alarmmanager
   ```

2. Disable Cacti's `DEBUG_SQL_FLOW` tracing before installation or enablement, as it can expose encryption-key material.
3. Install and enable **Alarm Manager** through Cacti's **Plugin Management** page. Installation creates the database schema and a plugin-specific encryption key.
4. Grant **Alarm Manager View** to readers. Administrators also need **Alarm Manager Administration** and Cacti realm 1.
5. Securely back up the `alarmmanager_key` record in Cacti's `settings_user` table (`user_id` 0; installs from before 1.0 move it there from user 1 automatically, so resetting the admin account's Cacti profile cannot delete it), or write a key backup with `cli/credentials.php --backup-dir=...`. Preserve the original key: encrypted credentials require it, and enablement or upgrades fail if it is missing or malformed.

### Uninstall or reinstall

Uninstall removes the Cacti registration and Intropage panels. Alarm Manager keeps its tables, encryption key, settings, and queued jobs for recovery. Reinstalling and enabling the plugin can resume pending work, including work from before uninstall.

If you are retiring Alarm Manager, allow the queues to drain if their remaining notifications should be sent. Pause delivery on the main poller before uninstall and verify that collectors have received the pause. Stop and disable any separately installed Alarm Manager systemd services on each poller. On reinstall, review the processing and delivery queues before resuming delivery.

### Upgrade from profile-era installations

If setup logs `legacy_profiles_require_route_migration`, keep the existing files and database together while you prepare the upgrade. Export or record each profile's destinations and the rules that reference it. Recreate those rules with direct destinations on a new installation before switching delivery. The upgrade stops before modifying a database that still has saved routing profiles.

### Configure notifications

1. Open **Alarm Manager → Alarm Destinations** and choose a provider preset or a generic integration. Presets start as disabled drafts.
2. Replace placeholder values, configure authentication and message fields, and use the preview and test controls to check the destination before enabling it. If a generic REST API or webhook URL contains a token (for example a Slack incoming-webhook URL), choose **Secret URL** authentication and paste the URL there: it is stored encrypted like other credentials, is never displayed, and stays out of configuration history and exports.
3. Open **Alarm Rules → Create a rule**, select one or more destinations, configure the filters you need, and enable the rule. **Notifications require an enabled, matching rule; an enabled endpoint alone does not send alarms.** A recovery has the severity Clear: when a rule matches on severity, include Clear so that recoveries are also sent.
4. HTTP destinations may use public, private and loopback addresses, but a destination whose host is or resolves to a link-local, unspecified or cloud instance-metadata address (for example 169.254.169.254) is refused with `http_destination_blocked`. Email attachments carry their data; a file path is refused. A file event log takes its lock from `<log>.lock` beside the log (created mode 0660), so the accounts that write the log must share a group with write access to its directory.
5. Review **Events** for processing and delivery results, and **Alarm Queue** for waiting messages and pause controls.

For custom source-plugin integrations, see the [sample event](https://github.com/Cacti/plugin_alarmmanager/blob/main/examples/event.json) and [examples](https://github.com/Cacti/plugin_alarmmanager/tree/main/examples).

### Workers and remote collectors

By default, Alarm Manager processes bounded batches at the end of each Cacti poller cycle; no separate cron job is needed. For resident workers, install the supplied [systemd service](https://github.com/Cacti/plugin_alarmmanager/blob/main/service/alarmmanager.service), adjusting its user, group, Cacti path, and PHP executable for your installation. Configure worker enablement and pool sizes on the **Alarm Manager** tab under **Console > Configuration > Settings** (**Enable Daemon**, **Processing Workers**, **Delivery Workers**).

For distributed installations, deploy the plugin files on the main poller and collectors, and enable the plugin through the main poller's Plugin Management page. Manage destinations, rules, credentials, worker settings, and delivery pause/resume on poller 1. Cacti synchronizes the configuration to remote collectors. Install the systemd service on each machine that will run resident workers, and ensure configured script executables and custom CA files exist at the same paths on the relevant collectors.

After upgrading, older mirrored alarms whose processing records were pruned need processing evidence before they appear in **Active conditions**. On the source collector, use `php cli/remote.php --seed=processing` with the documented `--after` cursor to queue retained processing records, then let collector sync deliver them. The main poller keeps unconfirmed lifecycle events available for that sync.

### Locks and high availability

Alarm Manager keeps the work that must not run twice at once (publishing the next
alarm of one producer stream, which the bridge used by thold, syslog and Cacti
device status does on each collector) in Cacti's process registry rather than in
`GET_LOCK()` when the registry can be trusted across hosts.  A named lock lives on
one database server, so it is neither shared by the nodes of a Galera cluster or a
proxy that spreads connections over them, nor kept across a failover.  The
registry is a table in the Cacti database, so it is shared by every node once it
is InnoDB with a unique key on the task, and each row records the host that
registered it so that poller maintenance prunes only its own host's entries.

| Cacti version | Lock used | Safe with more than one database node |
| --- | --- | --- |
| 1.3.0 and later (develop) | Process registry, once the 1.3.0 upgrade has converted the `processes` table | Yes |
| 1.2.x (1.2.29 and later) | `GET_LOCK()` | No: 1.2.x poller maintenance removes every registry entry whose pid is not alive on the local host, including a live entry from another host (Cacti/cacti#9360), so Alarm Manager does not use the registry there |

On Cacti 1.2.x, run Alarm Manager against a single database server (or a cluster
whose connections all go to one node) until a 1.2.x release with a host-aware
registry is available; Alarm Manager detects it and switches to the registry
without any change on your part.  No manual conversion of the `processes` table
is needed or used.

Each registry holder is the row it inserted, identified by the row's id: it renews
that row before handing an alarm to Alarm Manager (if the row is gone it reports
busy and leaves the alarm's pending receipt to `cli/producers.php --retry-pending`)
and removes only that row when it finishes, so a holder whose entry expired cannot
remove its successor's, even one with the same pid on another host.  The row is
also removed at PHP shutdown when a holder ends early (for example on a fatal
error).  An entry not renewed for 60 seconds, such as one left by a killed
process, is retired.
### Command-line tools

The `cli/` directory contains administration scripts. Run them with PHP from the plugin directory. Each prints its usage when called with invalid arguments.

- `cli/status.php` prints the current queue and worker metrics as JSON.
- `cli/submit_event.php --file=examples/event.json` submits an event from a JSON file.
- `cli/endpoint.php --endpoint=1 --file=examples/event.json --preview|--test-send` previews a destination's payload without sending, or queues one explicit test delivery.
- `cli/credentials.php` saves destination credentials (`--save=ENDPOINT_ID --file=...`, where `--file=php://stdin` avoids storing plaintext), writes a key backup (`--backup-dir=...`), rotates the key (`--rotate`), or restores credentials (`--restore=... --key-file=... --replace-local-credentials`).
- `cli/producers.php --retry-pending [--limit=100]` retries pending producer receipts using their original event IDs.
- `cli/remote.php` manages remote collectors: `--identity`, `--export-for=POLLER --endpoints=1,2 --output=...`, `--provision=...`, `--configure=...`, `--grant-file=...`, `--send [--limit=100]` and `--seed=event|processing|decision|delivery|attempt [--after=0 --limit=100]`. Secrets are read and written only through owner-private files.

### Intropage integration

When the [Intropage](https://github.com/Cacti/plugin_intropage) plugin is installed, Alarm Manager publishes its statistics dashboard cards as Intropage panels through Intropage's panel registration API. The panels are registered when Alarm Manager is installed, re-synchronized by the main poller on each cycle (a hash of the definitions and plugin version makes an unchanged sync a no-op), and withdrawn when Alarm Manager is uninstalled. Without Intropage nothing is registered and Alarm Manager works as before.

| Panel id | Title | Level | Width |
| --- | --- | --- | --- |
| `alarmmanager_fleet_overview` | Alarm overview | User | quarter-panel |
| `alarmmanager_fleet_transitions` | Transitions received | User | quarter-panel |
| `alarmmanager_fleet_severity` | Severity breakdown | User | quarter-panel |
| `alarmmanager_fleet_source` | Source breakdown (top 10) | User | quarter-panel |
| `alarmmanager_fleet_deliveries` | Delivery jobs created | User | quarter-panel |
| `alarmmanager_fleet_attempts` | Attempts started | User | quarter-panel |
| `alarmmanager_fleet_suppression` | Routing and suppression | User | quarter-panel |
| `alarmmanager_fleet_endpoints` | Endpoint performance (top 10) | User | quarter-panel |
| `alarmmanager_fleet_queues` | Current queues | User | quarter-panel |
| `alarmmanager_fleet_workers` | Current worker health | User | quarter-panel |

Each panel is rendered on the server from the same statistics as the dashboard's `dashboard_data` response, using the dashboard's default 24 hour window and no other filters, and refreshes every 5 minutes. Every panel is one Intropage column (`quarter-panel`) and starts at normal height. Like Intropage's own panels, a panel shows as many rows as the viewer's Intropage "Number of lines" setting allows (5 by default, doubled or tripled for taller panels; a row of tiles holds two tiles). When rows are cut, the last line reads "+N more" and links to the Alarm Manager dashboard. The panels are user panels (Intropage keeps one render per user). A panel shows data only to a user with the **Alarm Manager View** or **Alarm Manager Administration** realm, limited to the devices that user's Cacti permissions allow, like the dashboard; other users see a short permission notice. **Current worker health** is shown to Alarm Manager administrators only. On an install that registered the earlier system-level panels, the first sync moves each user's dashboard placements of a panel onto that user's own panel row, keeping their position and height. It then removes the shared row and its cached renders, and the next poller run fills each user's panel. A re-sync keeps a panel an administrator disabled in Intropage disabled, and the sync fingerprint ignores translated text, so the poller's locale never triggers a re-registration. The panel alarm follows the card: red for failed deliveries or attempts, critical or major alarms, endpoints with no successful attempts or a worker whose heartbeat is over 30 seconds old (workers that stopped cleanly are ignored); yellow for pending work, retries, minor or warning alarms, or more raised than recovered transitions; green otherwise, and grey when there is nothing to report. Alarm Manager has no site filter, so its panels declare no request variables.
### Provider setup

Selecting an integration opens its provider-specific fields and standard payload. Slack asks for a bot token, channel ID, and message. Twilio asks for account credentials, sender, recipient, and message. Telegram and PagerDuty keys use encrypted credentials rather than exported URLs or mappings. The selected provider is preserved through save/reopen, export/import, and collector synchronization.

Existing destinations remain custom integrations until explicitly converted. Changing providers asks before replacing message fields, disables the destination, and requires credentials for the new provider. Advanced message mappings remain available. Deploy matching plugin files to every delivering collector before using the new provider configuration.

### Twilio SMS

Choose the **Twilio SMS** destination preset. Enter your `AC...` **Account SID**. Choose **API Key SID and Secret** and enter the `SK...` key and secret, or choose **Account SID and Auth Token** and enter the Auth Token. The URL and Basic authentication header are generated automatically. Credentials use the existing encrypted storage and collector synchronization.

Set **Sender phone number** to your SMS-capable Twilio number and **Recipient phone number** to the recipient, both in E.164 format (for example, `+15551234567`). Edit **Message** for the alarm text, keeping it within 1,600 characters. Each destination sends to one recipient; use additional destinations for other recipients. Save the disabled draft, then enable it and use **Test destination**. Trial accounts require verified recipients, and sender registration and geographic permissions must allow the message.

The preset posts form-encoded fields and records Twilio's returned Message SID in delivery history. HTTP 201 confirms API acceptance; check Twilio Messaging logs for actual delivery. No delivery-status callback is installed. Long messages can incur multiple SMS segment charges. An uncertain response followed by a retry can send a duplicate SMS; the worker's idempotency header does not guarantee Twilio deduplication.

See the [Twilio Messages API](https://www.twilio.com/docs/messaging/api/message-resource) and [API key documentation](https://www.twilio.com/docs/iam/api-keys).

### Twilio recipients in alarm rules

In an alarm rule, select a Twilio destination and expand its destination section under **Message template**. Enter **Twilio recipients for this rule** as international numbers, one per line or separated by commas (up to 50). For example:

```text
+15551234567
+15557654321
```

The list replaces that destination's default recipient for this rule. Leave it blank to use the destination default. SMS and WhatsApp share the same number-list format; the WhatsApp prefix is applied automatically. Duplicate numbers are removed. Message customization is independent of the recipient list. If several rules match the same destination, the first matching rule by priority and ID supplies both the recipients and the message.

Each recipient has its own durable delivery record, retry status, and idempotency key. Successful recipients are not resent when a sibling fails. Removing a recipient from the matching rule cancels its queued send before transport execution. History shows the recipient alongside delivery results. An uncertain provider response can still cause a duplicate message to that recipient on retry.

Version 0.12.0 upgrades the delivery table to schema 13 without deleting history. Update all delivering collectors before using recipient lists. **Test destination** continues to use the destination default recipient; it does not evaluate a rule's recipient list.

### Twilio WhatsApp

Choose **Twilio WhatsApp** and enter the same Account SID and credential fields as SMS. Set **WhatsApp sender** to your approved WhatsApp sender and **WhatsApp recipient** to an opted-in recipient using `whatsapp:+15551234567` addresses. Set **Messaging Service SID** to the `MG...` service containing that sender and **Approved Template SID** to your approved `HX...` template.

Use a template such as `Cacti alarm: {{1}}.` with one variable. The **Combined text** mapping (`text`) fills variable `1`; JSON escaping is automatic and whitespace is collapsed to fit WhatsApp template-variable requirements. Do not add `Body` or `ContentVariables` mappings. Recovery events fill the same variable with the recovered alarm state. This template preset supports proactive alarms outside the 24-hour customer service window.

Save the disabled draft, enable it, then use **Test destination**. As with SMS, acceptance is not delivery confirmation; check Twilio Messaging logs. See [Twilio WhatsApp template setup](https://www.twilio.com/docs/whatsapp/tutorial/send-whatsapp-notification-messages-templates).

GPL-2.0-or-later. See [LICENSE](LICENSE) and [attribution](NOTICE.md).
