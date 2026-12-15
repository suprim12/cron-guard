<?php
/**
 * Cron Guard plugin for Craft CMS
 *
 * @link      https://suprim.com.au
 * @author suprim <support@suprim.com.au> <https://suprim.com.au>
 * @copyright Copyright (c) 2026 suprim
 */

namespace suprim\cronguard\services;

use Craft;
use craft\db\Query;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use DateTime;
use suprim\cronguard\helpers\Redact;
use suprim\cronguard\Plugin;
use Throwable;
use yii\base\Component;
use yii\db\Expression;
use yii\db\IntegrityException;

/**
 * Works out each command’s schedule from its runs, finds what’s wrong, and sends alerts once per problem.
 */
class Checker extends Component
{
    public const OK = 'ok';
    public const LEARNING = 'learning';
    public const IRREGULAR = 'irregular';
    public const FAILING = 'failing';
    public const STUCK = 'stuck';
    public const OVERDUE = 'overdue';
    public const SLOW = 'slow';
    public const OVERLAPPING = 'overlapping';
    public const MEMORY = 'memory';
    public const MUTED = 'muted';

    /** States that are problems, worst first. */
    public const PROBLEMS = [self::FAILING, self::STUCK, self::OVERLAPPING, self::OVERDUE, self::SLOW, self::MEMORY];

    /** Problems about how the last run went rather than whether it ran: not followed by “back to normal”. */
    public const WARNINGS = [self::SLOW, self::MEMORY];

    /** Seconds two copies of a command must both have been running before they count as overlapping. */
    private const OVERLAP_SECONDS = 60;

    /** Runs needed before a schedule is learnt. */
    public const RUNS_TO_LEARN = 4;

    /** Runs looked at to learn a schedule and a usual duration. */
    public const RUNS_LOOKED_AT = 21;

    /** Seconds after a command was reported fixed in which it failing again counts as flapping, and isn’t sent. */
    private const FLAP_SECONDS = 3600;

    /** Seconds between checks started by visits and other commands. */
    private const CHECK_EVERY = 300;

    /**
     * The status of every command, problems first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function statuses(?int $now = null): array
    {
        $now ??= time();
        $commands = (new Query())->from(Runs::TABLE_COMMANDS)->orderBy(['command' => SORT_ASC])->all();
        $runs = $this->recentRunsByCommand();
        $statuses = array_map(fn($command) => $this->status($command, $runs[(int)$command['id']] ?? [], $now), $commands);
        // A late command whose line of commands is still going isn’t missed: worked out once every status is known.
        foreach ($statuses as $i => $status) {
            if ($status['state'] === self::OVERDUE && $this->inBusyLine($status, $statuses, $now)) {
                $statuses[$i] = $this->status($commands[$i], $runs[(int)$commands[$i]['id']] ?? [], $now, null, true);
            }
        }
        usort($statuses, fn($a, $b) => [$this->rank($a['state']), $a['command']] <=> [$this->rank($b['state']), $b['command']]);

        return $statuses;
    }

    /**
     * What a command’s runs say about it.
     *
     * @param array<string, mixed> $command A row of the commands table.
     * @param array<int, array<string, mixed>> $runs Its latest runs, newest first.
     * @param array<int, array<string, mixed>>|null $openRuns No longer used.
     * @param bool $waiting Whether it’s waiting its turn in a line of commands that’s still going, so not missed.
     * @return array<string, mixed>
     */
    public function status(array $command, array $runs, int $now, ?array $openRuns = null, bool $waiting = false): array
    {
        $settings = Plugin::getInstance()->getSettings();
        $starts = array_map(fn($run) => $this->timestamp($run['startedAt']), $runs);
        $last = $runs[0] ?? null;
        $lastFinished = null;
        foreach ($runs as $run) {
            if ($run['exitCode'] !== null) {
                $lastFinished = $run;
                break;
            }
        }
        $durations = array_map(fn($run) => (int)$run['durationMs'] / 1000, array_filter($runs, fn($run) => $run['durationMs'] !== null));

        $interval = $this->configuredInterval($command, $settings->schedules);
        $learnt = $interval === null;
        // How long it may go between runs: its interval, or the longest of its usual gaps when its schedule has some
        // (weekdays only: three days over a weekend).
        $longestGap = $interval;
        if ($interval === null && ($schedule = $this->learntSchedule($starts))) {
            [$interval, $longestGap] = $schedule;
        }
        // The usual duration leaves out the last finished run, so a slow one is compared with the ones before it.
        $others = array_filter($runs, fn($run) => $run['durationMs'] !== null && $run['id'] !== ($lastFinished['id'] ?? null));
        $usualDuration = $this->median(array_map(fn($run) => (int)$run['durationMs'] / 1000, $others));

        $status = [
            'id' => (int)$command['id'],
            'command' => $command['command'],
            'route' => $command['route'],
            'muted' => $this->isMuted($command, $now),
            'mutedUntil' => $this->mutedUntil($command, $now),
            'alertState' => $command['alertState'],
            'alertedAt' => $command['alertedAt'],
            'interval' => $interval,
            'learnt' => $learnt,
            'runs' => count($runs),
            'lastStart' => $starts[0] ?? null,
            'lastRun' => $last,
            'lastOk' => $this->lastOk($runs),
            'usualDuration' => $usualDuration,
            'log' => [],
            // Finished runs in a row that failed, newest back.
            'failures' => $this->failuresInARow($runs),
            'state' => self::OK,
            'message' => '',
        ];

        $state = self::OK;
        $message = '';
        $running = $last !== null && $last['exitCode'] === null;
        $stuckAfter = max($settings->stuckMinutes * 60, ($usualDuration ?? 0) * 5);
        $copies = $this->runningCopies($runs, $now, $usualDuration);
        $memory = $lastFinished !== null ? $this->memoryUse($lastFinished) : null;

        if ($running && $settings->stuckMinutes > 0 && $now - $status['lastStart'] > $stuckAfter) {
            $state = self::STUCK;
            $message = sprintf('started %s ago and hasn’t finished: it’s stuck, or was stopped before it could (out of memory, a time limit or a restart)', $this->duration($now - $status['lastStart']));
        } elseif (count($copies) > 1 && !Plugin::getInstance()->runs->isIgnored([$command['command'], $command['route']], $settings->allowOverlap)) {
            $state = self::OVERLAPPING;
            $message = sprintf('is running %d times at once, the oldest started %s ago: each run takes longer than the time between them', count($copies), $this->duration($now - $this->timestamp(end($copies)['startedAt'])));
        } elseif ($lastFinished !== null && (int)$lastFinished['exitCode'] === Runs::EXIT_ABANDONED) {
            $state = self::FAILING;
            $message = 'stopped before it finished: killed for using too much memory or time, or the server restarted';
        } elseif ($lastFinished !== null && (int)$lastFinished['exitCode'] !== 0) {
            $state = self::FAILING;
            // Without the error’s own full stop, as the message gets one wherever it’s shown.
            $error = rtrim((string)$lastFinished['error'], ". \t\r\n");
            $message = sprintf('failed with exit code %d%s', $lastFinished['exitCode'], $error !== '' ? ': ' . $error : '');
            $status['log'] = $this->runLog($lastFinished);
        } elseif (!$running && $interval !== null && $status['lastStart'] !== null && $now - $status['lastStart'] > $longestGap + $this->grace($interval)
            && !$waiting) {
            $state = self::OVERDUE;
            $message = sprintf('hasn’t run for %s; it usually runs %s', $this->duration($now - $status['lastStart']), $this->every($interval));
        } elseif ($lastFinished !== null && $usualDuration !== null && count($durations) > self::RUNS_TO_LEARN
            && $lastFinished['durationMs'] / 1000 > $usualDuration * 3 && $lastFinished['durationMs'] / 1000 - $usualDuration > 60) {
            // Judged on the last finished run, running or not, so a check while the next one runs doesn’t clear it.
            $state = self::SLOW;
            $message = sprintf('took %s; it usually takes %s', $this->duration($lastFinished['durationMs'] / 1000), $this->duration($usualDuration));
        } elseif ($memory !== null && $settings->memoryWarnPercent > 0 && $memory[0] >= $memory[1] * $settings->memoryWarnPercent / 100) {
            $state = self::MEMORY;
            $message = sprintf('used %s of its %s memory limit: it’ll be killed if it needs much more', $this->megabytes($memory[0]), $this->megabytes($memory[1]));
        } elseif ($interval === null) {
            $state = count($starts) < self::RUNS_TO_LEARN ? self::LEARNING : self::IRREGULAR;
        }

        if ($status['muted']) {
            $state = self::MUTED;
        }
        $status['state'] = $state;
        $status['message'] = $message;

        return $status;
    }

    /**
     * Checks every command and sends what’s new: problems that started, ones still there after `remindHours`, and
     * ones that went away. Returns the alert sent, null when there was nothing to send, or false when another check
     * was already running.
     *
     * A command that fails again within an hour of being reported fixed is flapping: it isn’t sent again until its
     * reminder is due, and nor is its next recovery. What wasn’t delivered anywhere is tried again next time.
     *
     * At most one alert goes out every `alertGapMinutes`: what’s found in between waits for the next, and what’s fine
     * again by then isn’t sent at all. `$batch` is no longer used, and is kept so calls to it still work.
     *
     * @param int[]|null $commandIds Only these commands.
     * @return array{problems: array<int, array<string, mixed>>, recovered: array<int, array<string, mixed>>, stopped: bool}|false|null
     */
    public function check(?array $commandIds = null, ?int $now = null, bool $batch = false): array|false|null
    {
        $now ??= time();
        $mutex = Craft::$app->getMutex();
        $lock = 'cron-guard:check';
        if (!$mutex->acquire($lock, 5)) {
            return false;
        }

        try {
            $settings = Plugin::getInstance()->getSettings();
            $this->endMutes($now);
            $this->closeAbandoned($now);
            $statuses = $this->statuses($now);
            $hasChannels = Plugin::getInstance()->alerts->hasChannels();
            $problems = [];
            $recovered = [];
            // What to remember for each command: [alertState, alertedAt], and whether it waits on the alert going out.
            // Besides a state, alertState can be `state:quiet` (flapping, not sent), `state:logged` (found while
            // alerts had nowhere to go but the log) and `fixed:state` (fine again, with “back to normal” not sent).
            $changes = [];
            foreach ($statuses as $status) {
                if ($commandIds !== null && !in_array($status['id'], $commandIds, true)) {
                    continue;
                }
                $was = $status['alertState'];
                $fixedFrom = $was !== null && str_starts_with($was, 'fixed:') ? substr($was, 6) : null;
                if ($fixedFrom !== null) {
                    $was = null;
                }
                $wasState = $was !== null ? explode(':', $was)[0] : null;
                $quiet = $was !== null && str_ends_with($was, ':quiet');
                $logged = $was !== null && str_ends_with($was, ':logged');
                $lastAlert = $status['alertedAt'] !== null ? $this->timestamp($status['alertedAt']) : null;
                $isProblem = $this->isAlerted($status);

                if ($isProblem) {
                    // Only logged so far, and there’s somewhere to send it now: it’s new.
                    $isNew = $wasState !== $status['state'] || ($logged && $hasChannels);
                    if (!$isNew) {
                        if ($settings->remindHours > 0 && $lastAlert !== null && $now - $lastAlert > $settings->remindHours * 3600) {
                            $status['reminder'] = true;
                            $problems[] = $status;
                            $changes[$status['id']] = [$status['state'], $now, true];
                        }
                    } elseif ($was === null && $lastAlert !== null && $now - $lastAlert < self::FLAP_SECONDS
                        && ($fixedFrom === null || $fixedFrom === $status['state'])) {
                        // Flapping: back within the hour after it was reported fixed, or the same problem again after
                        // it was fixed without saying so. A different problem is news, and is sent.
                        $changes[$status['id']] = [$status['state'] . ':quiet', $lastAlert, false];
                    } else {
                        $status['reminder'] = false;
                        $problems[] = $status;
                        $changes[$status['id']] = [$status['state'], $now, true];
                    }
                } elseif ($was !== null && $status['state'] !== self::MUTED) {
                    if ($logged || in_array($wasState, self::WARNINGS, true)) {
                        // Never sent anywhere, or a slow run the next normal one just clears: nothing to report
                        // fixed, so a failure next isn’t flapping and is sent.
                        $changes[$status['id']] = [null, null, false];
                    } elseif ($quiet || !$settings->alertRecovered) {
                        $changes[$status['id']] = ['fixed:' . $wasState, $lastAlert, false];
                    } else {
                        $recovered[] = $status;
                        $changes[$status['id']] = [null, $now, true];
                    }
                }
            }

            $alert = null;
            $delivered = true;
            $loggedOnly = false;
            if ($problems || $recovered) {
                // When everything with a schedule is overdue, cron itself has most likely stopped.
                $scheduled = array_filter($statuses, fn($s) => $s['interval'] !== null && $s['state'] !== self::MUTED);
                $overdue = array_filter($scheduled, fn($s) => $s['state'] === self::OVERDUE);
                $alert = [
                    'problems' => $problems,
                    'recovered' => $recovered,
                    'stopped' => count($scheduled) > 1 && count($overdue) === count($scheduled),
                ];
                $gap = $settings->alertGapMinutes * 60;
                $lastSent = $gap > 0 ? $this->lastSent() : null;
                if ($lastSent !== null && $now - $lastSent >= 0 && $now - $lastSent < $gap) {
                    // An alert went out less than alertGapMinutes ago: this waits for the next one, with whatever else
                    // is found by then.
                    $alert = null;
                    $delivered = false;
                } else {
                    $results = Plugin::getInstance()->alerts->send($alert);
                    // No channels means it went to the log, and is sent once there’s a channel; otherwise one channel
                    // taking it is enough.
                    $loggedOnly = $results === [];
                    $delivered = $loggedOnly || in_array(true, $results, true);
                }
            }

            foreach ($changes as $id => [$state, $at, $needsDelivery]) {
                if ($needsDelivery && $state !== null && $loggedOnly) {
                    $state .= ':logged';
                }
                if ($delivered || !$needsDelivery) {
                    $this->remember($id, $state, $at);
                }
            }

            $this->sendSummaryIfDue($now);

            return $alert;
        } finally {
            $mutex->release($lock);
        }
    }

    /**
     * Whether a command’s state is one alerts are sent for, and the health URL answers 503 for. Slow runs and memory
     * warnings only are with `alertWarnings` on: they show on the utility page and widget either way.
     *
     * @param array<string, mixed> $status
     */
    public function isAlerted(array $status): bool
    {
        $settings = Plugin::getInstance()->getSettings();
        if (!in_array($status['state'], self::PROBLEMS, true)
            || (!$settings->alertWarnings && in_array($status['state'], self::WARNINGS, true))) {
            return false;
        }
        if ($status['state'] === self::FAILING && isset($status['failures'], $status['command'])) {
            $needed = (int)($settings->commandOptions($status['command'], $status['route'] ?? null)['failuresBeforeAlert'] ?? $settings->failuresBeforeAlert);

            return $status['failures'] >= max(1, $needed);
        }

        return true;
    }

    /**
     * How many finished runs in a row failed, from the newest back.
     *
     * @param array<int, array<string, mixed>> $runs Newest first.
     */
    private function failuresInARow(array $runs): int
    {
        $count = 0;
        foreach ($runs as $run) {
            if ($run['exitCode'] === null) {
                continue;
            }
            if ((int)$run['exitCode'] === 0) {
                break;
            }
            $count++;
        }

        return $count;
    }

    /**
     * Mutes a command for a while (`hour`, `day` or `week`) or until it’s turned off, or turns muting off.
     */
    public function mute(int $commandId, bool $muted, ?string $for = null): ?DateTime
    {
        $length = ['hour' => '1 hour', 'day' => '1 day', 'week' => '1 week'][(string)$for] ?? null;
        $until = $muted && $length !== null ? new DateTime("+$length") : null;
        $values = ['muted' => $muted, 'alertState' => null, 'alertedAt' => null];
        if (Craft::$app->getDb()->columnExists(Runs::TABLE_COMMANDS, 'mutedUntil')) {
            $values['mutedUntil'] = $until !== null ? Db::prepareDateForDb($until) : null;
        }
        Db::update(Runs::TABLE_COMMANDS, $values, ['id' => $commandId]);
        Craft::$app->getCache()->delete('cron-guard:badge');

        return $until;
    }

    /**
     * Sends the weekly summary once, on Monday from 8am in the site’s time zone, with `weeklySummary` on. Claimed in
     * the database first, so only one server or process sends it.
     */
    public function sendSummaryIfDue(int $now): bool
    {
        if (!Plugin::getInstance()->getSettings()->weeklySummary) {
            return false;
        }
        $local = (new DateTime("@$now"))->setTimezone(new \DateTimeZone(Craft::$app->getTimeZone()));
        if ((int)$local->format('N') !== 1 || (int)$local->format('G') < 8 || !Craft::$app->getDb()->tableExists(Runs::TABLE_SENT)) {
            return false;
        }
        try {
            Db::insert(Runs::TABLE_SENT, ['name' => 'summary:' . $local->format('o-\\WW')]);
        } catch (IntegrityException) {
            return false;
        }
        [$subject, $text] = $this->summary($now);
        Plugin::getInstance()->alerts->sendSummary($subject, $text);

        return true;
    }

    /**
     * The week’s summary as [subject, text]: runs and failures, what’s wrong or muted now, and the slowest commands.
     *
     * @return array{0: string, 1: string}
     */
    public function summary(int $now): array
    {
        $since = Db::prepareDateForDb(new DateTime('@' . ($now - 7 * 86400)));
        $rows = (new Query())->from(['r' => Runs::TABLE_RUNS])
            ->innerJoin(['c' => Runs::TABLE_COMMANDS], '[[c.id]] = [[r.commandId]]')
            ->select([
                'command' => 'c.command',
                'runs' => 'COUNT(*)',
                'failed' => 'SUM(CASE WHEN [[r.exitCode]] <> 0 THEN 1 ELSE 0 END)',
                'longest' => 'MAX([[r.durationMs]])',
            ])
            ->where(['>=', 'r.startedAt', $since])
            ->groupBy(['c.id', 'c.command'])
            ->all();
        $site = (string)(Craft::$app->getSystemName() ?: 'your site');
        $runs = array_sum(array_column($rows, 'runs'));
        $failed = array_filter($rows, fn($row) => (int)$row['failed'] > 0);
        usort($failed, fn($a, $b) => (int)$b['failed'] <=> (int)$a['failed']);
        $statuses = $this->statuses($now);
        $wrong = array_filter($statuses, fn($s) => $this->isAlerted($s));
        $muted = array_filter($statuses, fn($s) => $s['state'] === self::MUTED);
        // A second or more: “up to under a second” says nothing.
        $slowest = array_filter($rows, fn($row) => (int)$row['longest'] >= 1000);
        usort($slowest, fn($a, $b) => (int)$b['longest'] <=> (int)$a['longest']);

        $lines = [sprintf('In the last 7 days, %s ran %d time%s across %d command%s, and %d failed.',
            $site, $runs, $runs === 1 ? '' : 's', count($rows), count($rows) === 1 ? '' : 's', (int)array_sum(array_column($rows, 'failed')))];
        if ($wrong) {
            $lines[] = '';
            $lines[] = 'Needs a look now:';
            foreach ($wrong as $s) {
                $lines[] = '✗ ' . Redact::outgoing($s['command']) . ' ' . Redact::outgoing($s['message']) . '.';
            }
        }
        if ($failed) {
            $lines[] = '';
            $lines[] = 'Failed this week:';
            foreach (array_slice($failed, 0, 10) as $row) {
                $lines[] = sprintf('• %s: %d of %d run%s', Redact::outgoing($row['command']), $row['failed'], $row['runs'], (int)$row['runs'] === 1 ? '' : 's');
            }
        }
        if ($muted) {
            $lines[] = '';
            $lines[] = 'Muted:';
            foreach ($muted as $s) {
                $lines[] = '• ' . Redact::outgoing($s['command']) . ($s['mutedUntil'] ? ' until ' . Craft::$app->getFormatter()->asDatetime($s['mutedUntil'], 'short') : '');
            }
        }
        if ($slowest) {
            $lines[] = '';
            $lines[] = 'Slowest:';
            foreach (array_slice($slowest, 0, 5) as $row) {
                $lines[] = sprintf('• %s: up to %s', Redact::outgoing($row['command']), $this->duration((int)$row['longest'] / 1000));
            }
        }
        if (!$wrong && !$failed) {
            $lines[] = '';
            $lines[] = 'Everything ran as it should.';
        }
        $lines[] = '';
        $lines[] = \craft\helpers\UrlHelper::cpUrl('utilities/cron-guard');

        return ["Cron Guard’s week on $site", implode("\n", $lines)];
    }

    /**
     * When an alert last went out, from what each command remembers, so it holds across servers, cache clears and
     * cron and web requests alike. Problems only logged, with nowhere to send them, don’t count.
     */
    private function lastSent(): ?int
    {
        $last = (new Query())->from(Runs::TABLE_COMMANDS)
            ->where(['not', ['alertedAt' => null]])
            ->andWhere(['or', ['alertState' => null], ['not like', 'alertState', '%:logged', false]])
            ->max('alertedAt');

        return $last ? $this->timestamp($last) : null;
    }

    /**
     * Whether a late command is waiting its turn in a line of commands cron runs one after another, while the line takes
     * longer than usual: another command on the same schedule has started since this one last did, and is still going
     * or finished in the last five minutes. Checks run as each command ends, before the next starts, so a line that’s
     * going has nothing running at that moment. Two more of its intervals on (at most two hours) it’s missed anyway, so
     * a command taken out of its line, or one of two that just share a schedule, is still reported.
     *
     * @param array<string, mixed> $status
     * @param array<int, array<string, mixed>> $statuses
     */
    public function inBusyLine(array $status, array $statuses, int $now): bool
    {
        $interval = $status['interval'];
        if ($interval === null || $status['lastStart'] === null
            || $now - $status['lastStart'] > $interval + $this->grace($interval) + min($interval * 2, 7200)) {
            return false;
        }
        $settings = Plugin::getInstance()->getSettings();
        $processes = Plugin::getInstance()->runs;
        foreach ($statuses as $other) {
            $run = $other['lastRun'];
            if ($other['id'] === $status['id'] || $run === null || $other['interval'] === null
                || abs($other['interval'] - $interval) > $interval * 0.2
                || $other['lastStart'] <= $status['lastStart']
                || $processes->isIgnored([$other['command'], $other['route']], $settings->allowOverlap)) {
                continue;
            }
            if ($run['exitCode'] === null) {
                if ($now - $other['lastStart'] < 10800
                    && $processes->processRunning(isset($run['pid']) ? (int)$run['pid'] : null, $run['host'] ?? null) !== false) {
                    return true;
                }
            } elseif ($run['finishedAt'] !== null && $now - $this->timestamp($run['finishedAt']) <= 300) {
                return true;
            }
        }

        return false;
    }

    /**
     * Each state’s colour and label, for the utility and the widget.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public function labels(): array
    {
        return [
            self::OK => ['green', Craft::t('cron-guard', 'OK')],
            self::FAILING => ['red', Craft::t('cron-guard', 'Failed')],
            self::STUCK => ['red', Craft::t('cron-guard', 'Stuck')],
            self::OVERDUE => ['red', Craft::t('cron-guard', 'Missed')],
            self::SLOW => ['orange', Craft::t('cron-guard', 'Slow')],
            self::OVERLAPPING => ['red', Craft::t('cron-guard', 'Overlapping')],
            self::MEMORY => ['orange', Craft::t('cron-guard', 'Memory')],
            self::LEARNING => ['light', Craft::t('cron-guard', 'Learning')],
            self::IRREGULAR => ['light', Craft::t('cron-guard', 'No schedule')],
            self::MUTED => ['disabled', Craft::t('cron-guard', 'Muted')],
        ];
    }

    /**
     * When any command last started, or null before the first.
     *
     * @param array<int, array<string, mixed>> $statuses
     */
    public function lastAny(array $statuses): ?int
    {
        return $statuses ? max(array_map(fn($s) => $s['lastStart'] ?? 0, $statuses)) : null;
    }

    /**
     * Whether cron itself has most likely stopped, for the utility and widget: nothing has run for a day, though
     * something should run more often than that.
     *
     * @param array<int, array<string, mixed>> $statuses
     */
    public function cronStopped(array $statuses, int $now): bool
    {
        $lastAny = $this->lastAny($statuses);

        return $lastAny && $now - $lastAny > 86400 && array_filter($statuses, fn($s) => $s['interval'] && $s['interval'] < 86400);
    }

    /**
     * Closes runs that were killed before they could finish (out of memory, a time limit, a restart), once a newer run
     * of the same command has started and they’ve been open five times their usual time, and at least ten minutes.
     * They count as failed. The newest run is left open: it’s reported as stuck instead.
     *
     * A run whose process is still going on this server is left open, such as a long queue run while cron starts the
     * next ones each minute, for up to a day, in case its process ID has been used again since.
     */
    public function closeAbandoned(int $now): void
    {
        $open = (new Query())->from(Runs::TABLE_RUNS)->where(['exitCode' => null])->all();
        $runs = Plugin::getInstance()->runs;
        foreach ($open as $run) {
            $age = $now - $this->timestamp($run['startedAt']);
            if ($age < 86400 && $runs->processRunning(isset($run['pid']) ? (int)$run['pid'] : null, $run['host'] ?? null) === true) {
                continue;
            }
            $newer = (new Query())->from(Runs::TABLE_RUNS)
                ->where(['commandId' => $run['commandId']])
                ->andWhere(['>', 'id', $run['id']])
                ->exists();
            if (!$newer) {
                continue;
            }
            $usual = (new Query())->from(Runs::TABLE_RUNS)
                ->where(['commandId' => $run['commandId']])
                ->andWhere(['not', ['durationMs' => null]])
                ->orderBy(['id' => SORT_DESC])->limit(self::RUNS_LOOKED_AT)->column();
            $usual = $usual ? $this->median(array_map('intval', $usual)) / 1000 : 0;
            if ($age > max(600, $usual * 5)) {
                Db::update(Runs::TABLE_RUNS, [
                    'exitCode' => Runs::EXIT_ABANDONED,
                    'error' => 'Stopped before it finished.',
                ], ['id' => $run['id']]);
            }
        }
    }

    /**
     * The check after a command finishes: every command, so an alert that goes out has everything in it.
     */
    public function afterRun(int $commandId): void
    {
        // Claimed too, so visits don’t check again straight after, and old runs are pruned.
        $this->claimDue();
        $this->check();
    }

    /**
     * The check from visits and the health URL, at most every few minutes. `$before` runs first when it’s due.
     */
    public function checkIfDue(?callable $before = null): void
    {
        try {
            if (!$this->claimDue()) {
                return;
            }
            if ($before !== null) {
                $before();
            }
            $this->check();
        } catch (Throwable $e) {
            Craft::warning('Cron Guard’s check failed: ' . $e->getMessage(), 'cron-guard');
        }
    }

    /**
     * Whether it’s time for a full check, claiming it when it is. Old runs are pruned once an hour as well.
     */
    private function claimDue(): bool
    {
        $cache = Craft::$app->getCache();
        if (!$cache->add('cron-guard:checked', time(), self::CHECK_EVERY)) {
            return false;
        }
        if ($cache->add('cron-guard:pruned', time(), 3600)) {
            Plugin::getInstance()->runs->prune();
        }

        return true;
    }

    /**
     * Forgets which problems were sent, so the next check sends every problem there is now. For when alerts first get
     * somewhere to go: problems found before then only went to the log.
     */
    public function resendAll(): void
    {
        Db::update(Runs::TABLE_COMMANDS, ['alertState' => null, 'alertedAt' => null], ['not', ['alertState' => null]]);
        Craft::$app->getCache()->delete('cron-guard:badge');
        $this->resetDue();
    }

    /**
     * Forgets when a full check last ran, so the next one isn’t skipped (tests, and Run check now).
     */
    public function resetDue(): void
    {
        Craft::$app->getCache()->delete('cron-guard:checked');
    }

    /**
     * The time between runs, when it’s regular: at least four runs, and most gaps within half of the usual one.
     * Deploy and one-off commands come out irregular, so they’re never reported missing.
     *
     * @param int[] $starts Newest first.
     */
    public function learntInterval(array $starts): ?int
    {
        return $this->learntSchedule($starts)[0] ?? null;
    }

    /**
     * The usual time between runs and the longest gap it usually has (the 85th percentile, so a weekend’s gap in a
     * weekday schedule counts, and one past outage doesn’t), when its runs are regular.
     *
     * @param int[] $starts Newest first.
     * @return array{0: int, 1: int}|null
     */
    public function learntSchedule(array $starts): ?array
    {
        if (count($starts) < self::RUNS_TO_LEARN) {
            return null;
        }
        $gaps = [];
        for ($i = 0; $i < count($starts) - 1; $i++) {
            $gaps[] = $starts[$i] - $starts[$i + 1];
        }
        $usual = $this->median($gaps);
        if ($usual === null || $usual < 30) {
            return null;
        }
        $regular = count(array_filter($gaps, fn($gap) => $gap >= $usual * 0.5 && $gap <= $usual * 1.5));
        if ($regular / count($gaps) < 0.8) {
            return null;
        }
        sort($gaps);
        $longest = $gaps[(int)ceil(count($gaps) * 0.85) - 1];

        return [(int)round($usual), (int)max($usual, $longest)];
    }

    /**
     * How late a run may be before it’s reported missed: a whole interval, so a run really was missed rather than
     * started late, at least 5 minutes and at most 2 hours.
     */
    public function grace(int $interval): int
    {
        return (int)min(max($interval, 300), 7200);
    }

    /**
     * @param array<string, mixed> $command
     * @param array<string, int|string> $schedules
     */
    private function configuredInterval(array $command, array $schedules): ?int
    {
        $value = $schedules[$command['command']] ?? $schedules[$command['route']] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return max(60, (int)$value);
        }
        $seconds = strtotime('+' . ltrim((string)$value, '+'), 0);

        return $seconds ? max(60, $seconds) : null;
    }

    /**
     * Every command’s latest runs, newest first, by command id, in one query.
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    public function recentRunsByCommand(): array
    {
        $ranked = (new Query())
            ->select(['*', 'rn' => new Expression('ROW_NUMBER() OVER (PARTITION BY [[commandId]] ORDER BY [[startedAt]] DESC, [[id]] DESC)')])
            ->from(Runs::TABLE_RUNS);
        $byCommand = [];
        foreach ((new Query())->from(['r' => $ranked])->where(['<=', 'rn', self::RUNS_LOOKED_AT])->orderBy(['commandId' => SORT_ASC, 'rn' => SORT_ASC])->all() as $run) {
            unset($run['rn']);
            $byCommand[(int)$run['commandId']][] = $run;
        }

        return $byCommand;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function recentRuns(int $commandId, int $limit = self::RUNS_LOOKED_AT): array
    {
        return (new Query())->from(Runs::TABLE_RUNS)->where(['commandId' => $commandId])
            ->orderBy(['startedAt' => SORT_DESC, 'id' => SORT_DESC])->limit($limit)->all();
    }

    /**
     * @param array<int, array<string, mixed>> $runs
     * @return array<string, mixed>|null
     */
    private function lastOk(array $runs): ?array
    {
        foreach ($runs as $run) {
            if ($run['exitCode'] !== null && (int)$run['exitCode'] === 0) {
                return $run;
            }
        }

        return null;
    }

    /**
     * A command’s runs going at the same time, newest first: open, running for a minute or more, and not known to
     * have stopped. A process that can’t be asked, such as one on another server or in another container, counts only
     * for five times the command’s usual time and at least ten minutes, so a run killed there isn’t taken for a copy
     * still going.
     *
     * @param array<int, array<string, mixed>> $runs
     * @return array<int, array<string, mixed>>
     */
    public function runningCopies(array $runs, int $now, ?float $usualDuration = null): array
    {
        $processes = Plugin::getInstance()->runs;
        $unknownFor = max(600, ($usualDuration ?? 0) * 5);

        return array_values(array_filter($runs, function($run) use ($now, $processes, $unknownFor) {
            if ($run['exitCode'] !== null) {
                return false;
            }
            $age = $now - $this->timestamp($run['startedAt']);
            if ($age < self::OVERLAP_SECONDS) {
                return false;
            }
            $running = $processes->processRunning(isset($run['pid']) ? (int)$run['pid'] : null, $run['host'] ?? null);

            return $running === true || ($running === null && $age <= $unknownFor);
        }));
    }

    /**
     * A finished run’s peak memory and PHP’s memory limit, in bytes, when it had one.
     *
     * @param array<string, mixed> $run
     * @return array{0: int, 1: int}|null
     */
    public function memoryUse(array $run): ?array
    {
        $limit = (int)($run['memoryLimit'] ?? 0);
        $used = (int)($run['memory'] ?? 0);

        return $limit > 0 && $used > 0 ? [$used, $limit] : null;
    }

    /**
     * The errors and warnings Craft logged during a failed run.
     *
     * @param array<string, mixed> $run
     * @return array<int, array{level: string, category: string, message: string}>
     */
    public function runLog(array $run): array
    {
        if (empty($run['log'])) {
            return [];
        }
        $log = json_decode((string)$run['log'], true);

        return is_array($log) ? $log : [];
    }

    /**
     * Bytes in megabytes: “470 MB”.
     */
    public function megabytes(int|float $bytes): string
    {
        return round($bytes / 1048576) . ' MB';
    }

    /**
     * Whether a command is muted now: muted until it’s turned off, or for a while that hasn’t ended.
     *
     * @param array<string, mixed> $command
     */
    public function isMuted(array $command, int $now): bool
    {
        if (!$command['muted']) {
            return false;
        }
        $until = $command['mutedUntil'] ?? null;

        return $until === null || $this->timestamp($until) > $now;
    }

    /**
     * When a mute for a while ends, while it hasn’t yet.
     *
     * @param array<string, mixed> $command
     */
    private function mutedUntil(array $command, int $now): ?int
    {
        $until = $command['mutedUntil'] ?? null;

        return $command['muted'] && $until !== null && $this->timestamp($until) > $now ? $this->timestamp($until) : null;
    }

    /**
     * Turns off mutes whose time is up, so their commands are watched again, and pruned like any other.
     */
    public function endMutes(int $now): void
    {
        try {
            Db::update(Runs::TABLE_COMMANDS, ['muted' => false, 'mutedUntil' => null, 'alertState' => null, 'alertedAt' => null], [
                'and',
                ['muted' => true],
                ['not', ['mutedUntil' => null]],
                ['<=', 'mutedUntil', Db::prepareDateForDb(new DateTime("@$now"))],
            ]);
        } catch (Throwable) {
            // Not until the 1.1.0 migration has run.
        }
    }

    private function remember(int $commandId, ?string $state, ?int $at): void
    {
        Db::update(Runs::TABLE_COMMANDS, [
            'alertState' => $state,
            'alertedAt' => $at !== null ? Db::prepareDateForDb(new DateTime("@$at")) : null,
        ], ['id' => $commandId]);
        Craft::$app->getCache()->delete('cron-guard:badge');
    }

    private function rank(string $state): int
    {
        $index = array_search($state, self::PROBLEMS, true);

        return $index === false ? 10 + (int)array_search($state, [self::OK, self::LEARNING, self::IRREGULAR, self::MUTED], true) : $index;
    }

    /**
     * @param array<int, int|float> $values
     */
    private function median(array $values): ?float
    {
        if (!$values) {
            return null;
        }
        $values = array_values($values);
        sort($values);
        $middle = intdiv(count($values), 2);

        return count($values) % 2 ? (float)$values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
    }

    public function timestamp(mixed $date): int
    {
        $dateTime = DateTimeHelper::toDateTime($date);

        return $dateTime ? $dateTime->getTimestamp() : 0;
    }

    /**
     * How often, in words: “every 5 minutes”, “every hour”, “every day”.
     */
    public function every(int $seconds): string
    {
        $duration = $this->duration($seconds);

        return 'every ' . (str_starts_with($duration, '1 ') ? substr($duration, 2) : $duration);
    }

    /**
     * A length of time in words: “45 seconds”, “5 minutes”, “3 hours”, “2 days”.
     */
    public function duration(float|int $seconds): string
    {
        // Such as a queue run with nothing to do, rather than “0 seconds”.
        if ($seconds < 0.5) {
            return 'under a second';
        }
        $seconds = (int)round($seconds);
        [$value, $unit] = match (true) {
            $seconds < 60 => [$seconds, 'second'],
            $seconds < 3600 => [$seconds / 60, 'minute'],
            $seconds < 82800 => [$seconds / 3600, 'hour'],
            default => [$seconds / 86400, 'day'],
        };
        $value = round($value, $value < 10 && $unit !== 'second' ? 1 : 0);
        $value = $value == (int)$value ? (int)$value : $value;

        return $value . ' ' . $unit . ($value == 1 ? '' : 's');
    }
}
