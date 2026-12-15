# Release Notes for Cron Guard

## 1.2.0 - 2026-12-16

### Added
- Only send alerts from some environments, such as `production`, so staging doesn't send them too (**Only send from these environments**, `alertEnvironments`). Other environments record runs and log what's wrong.
- Wait for failures in a row before a command is sent, for commands that sometimes fail once and work next time (**Failures in a row before it's sent**, `failuresBeforeAlert`).
- Options for some commands in `config/cron-guard.php`: `failuresBeforeAlert`, and `emails`, `chatWebhook` and `webhookUrl` to send their alerts somewhere else (`commands`).
- A **Mute for a day** link with each problem in alert emails. It asks before muting, works without signing in, and is good for a week.
- **Don't watch** and **It runs every…** on a command's page, for admins: stop watching a command, or set its schedule rather than waiting for it to be learnt.
- Heartbeats: jobs that aren't Craft commands, such as a backup script, call `actions/cron-guard/health/ping?name=…` as they finish, and are watched like a command.
- A **Weekly summary** email each Monday morning, off by default: runs and failures, what needs a look or is muted, and the slowest commands.
- Alert emails say which site sent them, such as `staging.example.com`, so staging and production can be told apart when they share a name. Email templates get it as `host`.

### Fixed
- The Don't watch list only matched a command's route, so a command with its arguments, such as `feed-me/feeds/queue --id=3`, couldn't be left out on its own. It matches the whole command too.
- Commands cron runs one after another, in a line, were still reported as missed when the line ran long. The check runs as each command ends, before the next one starts, so nothing was running at that moment. A late command is now waiting its turn while another command on the same schedule has run since it last did. Two more of its intervals on (at most two hours), it's missed anyway.
- At most one alert an hour didn't hold when Craft's cache was cleared, or wasn't shared between cron and the web server. When the last alert went out is now read from the database.

## 1.1.1 - 2026-12-15

### Added
- At most one alert an hour. The first problem is sent straight away, and what's found in the next hour goes out together in the next alert. A problem that fixes itself by then isn't sent at all. Set it under **What’s sent** on the settings page (`alertGapMinutes`; `0` sends each problem as it's found).

### Fixed
- A busy stretch could send several alerts a minute, one for each command as it finished.
- Commands that started late were reported as missed. A command is now missed only when a whole run didn't happen: it's late by at least its interval (at least 5 minutes, at most 2 hours). One waiting behind another command that's still running, such as the next in a line of commands cron runs one after another, isn't missed.

## 1.1.0 - 2026-12-11

### Added
- A **Cron Guard** dashboard widget: whether every command is running as it should, the ones that need a look with what’s wrong, and when cron itself has most likely stopped. It’s there for people who can use the Cron Guard utility.
- A failed run keeps the errors and warnings Craft logged while it ran, so you can see why it failed without opening log files. They’re on its command’s page, and with `logInAlerts` on, the last few errors are in the alert and all of them in the webhook’s `log`.
- Commands near their memory limit: a run that used 85% or more of PHP’s memory limit is reported before the command is killed for running out (`memoryWarnPercent`). Each run’s memory shows with the limit.
- Overlapping runs: two or more runs of a command going at once, as each takes longer than the time between them, are reported. `queue/run` is left out, as Craft runs several side by side (`allowOverlap`).
- Secrets are masked before error and log messages are saved: passwords, tokens and keys, credentials in URLs, and well-known key formats, with your own patterns in `redact`. Alerts and the health URL mask them in command names too, and shorten email addresses.
- Mute a command for an hour, a day or a week, as well as until you turn it off. It’s watched again on its own when the time is up, and a problem still there is sent then.

### Changed
- Alerts only go out when something is wrong: a command failed, got stuck, was missed or is overlapping. Slow runs and memory warnings show on the utility page and widget but aren't sent unless **Slow runs and memory warnings** is turned on, and “back to normal” isn't sent unless **Back to normal** is: both are under **What’s sent** on the settings page (`alertWarnings` and `alertRecovered` in the config file).
- Alerts are batched. Commands back to normal go out together with the next full check, every few minutes, instead of one email each as they run. A new problem is still sent at once, but if an alert went out in the last five minutes it waits for that check too. When twenty commands fail or recover together, you get one alert instead of twenty. When nothing else runs within a few minutes to start that check, it’s sent straight away.

### Fixed
- Problems found before an email address or webhook was set up only went to the log, and weren’t sent once one was until their reminder a day later. They’re now sent with the next check, however the address or webhook arrives: the settings page, project config or an environment variable.
- The health URL answered 503 for a slow run, which isn’t broken. Slow runs and memory warnings now only count with **Slow runs and memory warnings** turned on.
- A command that failed within an hour of a slow-run alert wasn’t reported until a day later, as if it were flapping. It’s now sent straight away.
- A command’s usual run time left out one of its runs after a run was killed, so its stuck time and the slow-run check could be off.
- Each piece of code run with `php craft exec` was listed as a command of its own, such as `exec echo 1;`. `exec` is no longer watched, and the ones recorded are removed.
- A long run still going showed as “Didn’t finish” on its command’s page once a newer run had started. It now reads “Running, or stopped before it finished”, as the newest does.
- An error message with `<!channel>` or `@everyone` in it, such as one quoting a feed’s data, could ping a whole Slack or Discord channel, or add a link to a Slack alert. They’re now shown as text.
- `cron-guard/check/status` showed a muted command that hadn’t had four runs yet as irregular, rather than learning.

## 1.0.3 - 2026-11-24

### Fixed
- Commands on the Don’t watch list, such as `migrate/*` and `plugin/*`, were watched once the settings page had been saved: the list was saved as one line. It’s split into its lines again, including a list already saved that way.

## 1.0.2 - 2026-11-22

### Fixed
- Each queue job was listed as a command of its own, such as `queue/exec 672202 300 1 2761154`: `queue/run` runs each job in a process of its own. Those are no longer watched, whatever the Don’t watch list says, and the ones recorded are removed. A job’s time still counts in its `queue/run`.
- Runs shorter than half a second showed as taking “0 seconds”; they now take “under a second”.

## 1.0.1 - 2026-11-22

### Fixed
- A long run still going, such as a queue run working through an import while cron starts the next ones each minute, was reported as killed after ten minutes, then as back to normal once it finished. A run whose process is still going on the same server is now left alone.
- The health URL on the settings page was the control panel’s address, which uptime monitors can’t reach where the control panel is on its own domain or limited to some IPs. It’s now the site’s own address.
- Failed runs whose error ends with a full stop were reported with two, such as “Couldn’t connect.. Last ran fine”.

## 1.0.0 - 2026-11-21

### Added
- Records every Craft command cron runs: when it started, how long it took, its memory use, and how it ended, including the error of an exception or a crash.
- Learns each command's schedule from its runs, and recognises commands that run now and then, such as on deploy, so they're never reported missing.
- Reports commands that failed, were missed, are stuck or ran slow, and when cron itself has stopped.
- Alerts by email, to Slack, Discord or Microsoft Teams, and to a webhook, each sent once, again after 24 hours while still there, and with a message when it's back to normal.
- **Utilities → Cron Guard**: every command with its status, schedule, last run and usual run time, and each command's runs, with Mute and Forget.
- A health URL for uptime monitors: 200 while every command is fine, 503 when one isn't.
- `cron-guard/check`, `cron-guard/check/status` and `cron-guard/check/test-alert` commands.
- `Alerts::EVENT_BEFORE_SEND`, to send alerts your own way.
- HTML alert emails, and `emailTemplate` to use a site template of your own, written in Twig or MJML.
