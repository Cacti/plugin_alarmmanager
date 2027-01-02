## ChangeLog

--- 1.1 ---

* feature: Add mirrored remote-collector alarms to Active conditions and dashboard totals, with collector history recovery and synchronization improvements
* feature: Refresh live dashboard data, improve mobile event dialogs and dropdowns, and expand Alarm Manager administration and panel integration
* fix: Repair schema tables when the recorded schema version is current, preserve profile routes during upgrades, and retain queued work across uninstall and reinstall
* fix: Keep daemon worker options when Cacti loads settings and improve worker startup behavior
* dev: Refactor the Pest suite and update translations and CI dependencies

--- 1.0.3 ---

* issue#90: Prune the backlog of the history sync outbox in repeated batches per poller run, for at most 10 seconds, instead of 1000 rows per run
* issue#91: Return to Alarm Rules after deleting a rule, instead of opening Destinations
* feature: Rebuild the statistics dashboard on Cacti's shared card library: drag cards (or move them with the arrow keys), expand, enlarge, refresh, remove and add them, with the layout and refresh interval saved per user, equal card heights in each row, and charts drawn on the server
* feature: Give the Events and Active conditions pages one search, as Syslog has: a "Search events" panel with AND/OR/NOT/Group conditions, Search and Clear beside them and a "Search help" note, folded to a one-line summary until "Edit filters" is clicked; each page remembers its own search, and the raw filter JSON editor is gone
* feature: Limit Events by time with a "Received in the last" search condition (1 hour to 30 days) instead of a time range; a fresh search, and Clear, starts with "Received in the last 24 hours", and a search without it covers all time
* feature: The dashboard has no search: its toolbar keeps the time range, which applies as soon as it changes, Add card and Refresh
* feature: Add an "Alarm overview" card, also published as an Intropage panel, and register every Intropage panel from the same card list as the dashboard
* feature: Add palette stylesheets for the Canvas and Daybreak themes
* feature: Replace the Source, Severity, Device ID, Transition, Status type, Status, Reason, Endpoint ID, Collector ID and Acknowledged filters with search conditions: Destination and Collector accept numeric IDs with names suggested, mirrored collector events are always listed, and each dashboard number opens its records with a search of its own condition and, except for queued work, a Received condition for the dashboard's window; old `source=`, `severity=` and Events `range=` links are ignored
* issue: Endpoint performance links require an attempt on the selected destination, excluding pending deliveries that have never been attempted there
* feature: Remove the Event row ID filter and search condition; an event's details open from its Record ID
* issue: Emptying the Endpoint ID or Event row ID filter no longer makes every Alarm Manager page fail on Cacti 1.2.29 to 1.2.31 and develop; both filters are gone
* issue#87: Close the outage of a device that is disabled in Cacti while it is down. The alarm stayed in Active conditions until the device was enabled again and came up. As with a deleted device, the closing event is kept in history and notifies no one
* issue#87: State in the rule form that a recovery has the severity Clear. A rule that matches only other severities, for example Critical and Major, sends the alarm but not its recovery, so an incident at the destination stays open. Matching did not change: add Clear to such rules
* feature: Match Alarm Rules on the alarm type (with the types of recent alarms suggested) and on the name of the source plugin's rule, label the `hmib` source "Host MIB", and list an enabled Host MIB, Syslog or Thold plugin as an alarm source before its first alarm
* issue#49: Load the dashboard statistics on the first visit from another Cacti page; Cacti runs the page's scripts before it updates the address, so the relative data request went to `/cacti/alarmmanager.php` and failed until the tab was clicked again or the page refreshed

--- 1.0.2 ---

* feature#48: Ship a palette stylesheet for each Cacti theme (cacti, carrot, classic, dark, deepness, emerald, hollyberry, linklight, midwinter, modern, paper-plane, paw, raspberry, sunrise) in `css/<theme>.css`, loaded after `dashboard.css` for the active theme; Deepness, Emerald, Linklight and Midwinter follow their own palette variables (and Midwinter and Linklight their light/dark color mode), and Sunrise and Emerald now get a dark palette instead of the light one
* feature#46: Rename the "Alarm Manager Settings" console menu to "Alarm Manager" and title its administration pages "Alarm Manager Administration"
* feature#47: Open the Events report from each tile of the "Transitions received" Intropage panel, filtered to the panel's window and that transition, and count mirrored remote-collector events in the transitions totals the way the Events report lists them

--- 1.0.1 ---

* feature#43: Share the Alarm Manager dashboard cards with Intropage: register the nine statistics cards as Intropage panels (per user, checked against the Alarm Manager View realm and scoped to the user's device policy, with the worker health card limited to administrators), rendered on the server with the shared Card API widgets, registered on install, re-synchronized by the main poller, withdrawn on uninstall, and moving existing shared panels to per-user panels that keep their dashboard placements

--- 1.0 ---

* security: Apply the viewer's Cacti device policy, filters and search conditions to mirrored remote-collector alarms in the Events and Active conditions reports, which previously showed every device's mirrored alarms to any viewer
* security: HTML-encode event values, for example a device's SNMP sysLocation, in HTML email bodies, leaving the administrator's own template markup as written
* security: Refuse a symlink at the output name of `cli/remote.php --export-for`, require the output directory to be owned by the running user and closed to group and others, and check the opened file against the path, so the plaintext credential bundle cannot be written into the web-served plugin directory
* security: Remove the inbound HTTP alarm endpoint, bearer-token API clients and the separate collector HTTP sync endpoints with their shared secrets; producers submit through the in-process `alarmmanager_submit` hook and collectors transfer history over Cacti's own collector-to-main database connection
* security: Hex-escape `<`, `>` and `&` in event log file lines, refuse event log file names that PHP or a web server would execute, and refuse to write when the opened file is no longer the regular file at the checked path
* security: Take the event log lock from `<log>.lock` beside the log, refusing a link, FIFO or other non-regular file at that name and never creating a file through a link, instead of from a predictable name in the shared temporary directory; every account that writes the log shares the lock
* security: Refuse email attachments that name a file, absolute, relative or base64-encoded (which Cacti's mailer decodes), both when a destination is saved and before the mail is sent, so a destination can no longer mail a file the poller can read
* security: Refuse HTTP destinations whose host is, or resolves to, a link-local, unspecified or cloud instance-metadata address (including its IPv4-mapped and NAT64 forms), and pin each request to the addresses checked, retrying later instead of sending when a name does not resolve; zone-scoped IPv6 literals are refused
* security: Keep the credential key as `settings_user` owner 0, moving it there from user 1 on upgrade, so resetting the admin account's Cacti profile no longer deletes it
* security: Add a Secret URL authentication type for generic REST API and webhook destinations, so a URL that contains a token, such as a Slack incoming webhook, is stored encrypted instead of in the exported and replicated configuration
* issue#40: Use Cacti's process registry for the producer stream lock only on a host-aware core (Cacti 1.3.0 / develop), and keep `GET_LOCK()` on Cacti 1.2.x, whose poller maintenance removes other hosts' live registry entries (Cacti/cacti#9360); release a held entry at PHP shutdown as well as in `finally` (rolling back a transaction the holder left open, and never releasing a forked parent's entry), retire an abandoned entry after 60 seconds instead of 300 until the submit hook starts, which keeps the 300 second lease as it cannot renew, and drop the unused local-pid expiry path and the manual 1.2.29 to 1.2.31 table conversion from the README
* issue#37: Hash remote report identities with `SHA2(..., 256)` (the previous length returned NULL) in the stream key column's character set, so the Active conditions report no longer fails with an illegal mix of collations, and report an event log file that cannot be opened instead of writing to an invalid handle
* issue#15: Fix the install stopping at "Awaiting Configuration" on MariaDB 11.x, where the schema v4 device backfill failed with an illegal mix of collations, and write each schema step failure to the Cacti log
* issue: Publish each producer stream's alarms under one holder across a database cluster through Cacti's process registry instead of a per-node named lock (Cacti/plugin_syslog#502); the holder renews and releases only the registry row it inserted, and an alarm whose entry was lost before submission stays pending for `cli/producers.php --retry-pending`
* issue: Point the `alarmmanager_daemon.php` usage text to the Daemon section of the Alarm Manager tab under Console > Configuration > Settings
* issue: Repair a corrupt `workers.json` even when the Settings equal the defaults, keep the history the Active conditions report, ownership handoff and collector sync cursor depend on during purges, apply the Events routing filters to mirrored collector events, keep an explicit port in a ServiceNow instance URL, and redirect old `tab=decisions` links
* issue: Clear tracked device conditions when Cacti confirms the device UP even when its recovery timestamp is stale or missing, and close locally raised outages of a device reassigned to another collector without taking over its new collector's alarms
* issue: Repeat Cacti's plugin-state replication at request shutdown after activation on the main poller, so collectors receive the final enabled status on Cacti 1.2
* issue: Fix administration and report tab navigation and collector-history filters returning misleading permission errors, and the `FILTER_CALLBACK` options passed to Cacti's request helpers
* issue: Show the captured device name beside its ID in Events, falling back to the hostname when the description is empty
* issue: Avoid missing row id warnings in event routing details
* feature: Add SNMP trap (v2c and v3, trap or INFORM, sent as Cacti's CACTI-MIB `cactiNotify`) and syslog (RFC 5424 or RFC 3164 over UDP, TCP or verified TLS) destinations
* feature: Add Twilio SMS and WhatsApp destinations with per-rule recipient lists delivered independently
* feature: Add Slack, Telegram, PagerDuty Events v2, ServiceNow incident and Microsoft Teams Workflows destination presets
* feature: Add per-transition HTTP URL and method overrides, so one endpoint can create an incident on raise and update or resolve it on recovery using the recorded external reference
* feature: Add a configurable event log that records every event to the Cacti log or a size-rotated JSON Lines file, log each delivery outcome, and report queue depth in the poller statistics
* feature: Capture Cacti's administrator alerts (the core `admin_alert` hook) as Alarm Manager events, so they are routed through Alarm Rules and destinations
* feature: Require an enabled matching Alarm Rule before notifying, instead of routing to every destination when no rule exists, and recheck queued alarms before delivery; unrouted alarms are kept with a no-route decision
* feature: Build Alarm Rules with a shared AND/OR/NOT condition builder for alarm source, severity, change, device, collector, summary and device tags, with Applies to all alarm sources and Applies to all devices options
* feature: Match Alarm Rule device conditions on Cacti location, poller, site, device template, hostname, description and SNMP system location, and send one rule to several destinations
* feature: Add notification schedules, maintenance windows, repeat suppression and per-rule message templates shown as cards
* feature: Merge Routing decisions, delivery jobs, processing and attempts into Events, with a Routing column, per-destination outcomes, routing search conditions and replay of failed deliveries
* feature: Move Alarm Manager configuration to Console > Configuration > Settings > Alarm Manager, with device alarm summaries, daemon workers and history retention as native Cacti settings replicated to collectors; a poller-cycle purge removes history older than the retention period in bounded batches
* feature: Add configurable Offline, Recovering and Online summaries for captured Cacti device alarms, keeping a recovering device's condition active until it is up
* feature: Replicate destinations, rules, credentials, worker settings and queue pause/resume from the main poller to collectors through Cacti's full remote synchronization, with each collector keeping its own credential key
* feature: Show the alarm queue as a counter with a confirm dialog for clearing it, and show event payloads in a dialog instead of an inline column
* feature: Add an Alarm Manager top-level tab with realm-controlled access, and an Alarm Manager Settings console menu for administration
* feature: Render the statistics dashboard with the shared Cacti Card API, bundling `cards.css`, `card-widgets.css` and `cards.js` for cores that do not ship them
* feature: Add 42 language catalogs matching Cacti core
* feature: Choose endpoint authentication (None, Bearer, Basic or custom headers) from a dropdown with encrypted credentials, keeping saved credentials unless replaced
* feature: Alarm event contract, durable ingestion, alarm lifecycle and episodes, multi-process supervisor with processing and delivery workers and lease recovery, REST API, webhook, email and script transports, and device status capture with remote collector reconciliation
* refactor: Route suppression through an ordered list of suppressor classes, and read and write alarm condition state and episode history through one `AlarmStateStore` class
* refactor: Assign endpoint, rule and destination ids in the database, keep integration ids directly on rules, and drop tables of retired features (schema 7 to 14) while preserving existing identities on upgrade
* refactor: Run in two modes, poller-integrated or the resident daemon from one systemd unit, without cron, and consolidate the schema and includes
* dev: Use PHP 8.2 idioms and replace constructs deprecated in PHP 8.5
* dev: Require full unit test coverage of changed lines in CI, run PHP 8.2 to 8.6 against Cacti 1.2.x and develop, and address code scanning alerts in tests and CI
* dev: Add Cacti license headers, request validation, Cacti logging and gettext conventions, and the PHPStan, PHP-CS-Fixer and Pest toolchain

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.
