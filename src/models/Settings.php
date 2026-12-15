<?php
/**
 * Cron Guard plugin for Craft CMS
 *
 * @link      https://suprim.com.au
 * @author suprim <support@suprim.com.au> <https://suprim.com.au>
 * @copyright Copyright (c) 2026 suprim
 */

namespace suprim\cronguard\models;

use craft\base\Model;
use craft\helpers\App;
use suprim\cronguard\Plugin;

/**
 * Where alerts go and what isn’t watched are on the settings page; the rest is for config/cron-guard.php.
 */
class Settings extends Model
{
    /** Email addresses alerts go to, one a line or separated by commas. Environment variables work. */
    public string $emails = '';

    /** A Slack, Discord or Microsoft Teams incoming webhook URL. */
    public string $chatWebhook = '';

    /** A URL alerts are posted to as JSON. */
    public string $webhookUrl = '';

    /** Opens the health URL to uptime monitors that send it; empty keeps the health URL off. */
    public string $healthToken = '';

    /**
     * Commands that aren’t watched, one a line, with * for any part (`resave/*`). Deploy and setup commands are left
     * out by default, as they run when someone deploys, not on a schedule.
     *
     * @var string[]
     */
    public array $ignore = [
        'help',
        'up',
        'on',
        'off',
        'install/*',
        'setup/*',
        'migrate/*',
        'project-config/*',
        'plugin/*',
        'clear-caches/*',
        'cache/*',
        'queue/listen',
        'cron-guard/*',
    ];

    // Config file only

    /**
     * Expected time between runs for commands whose schedule shouldn’t be learnt, by command or route, as a number
     * of seconds or a string like '1 day'. `['db/backup' => '1 day']`.
     *
     * @var array<string, int|string>
     */
    public array $schedules = [];

    /** Also watch commands run by hand in a terminal. */
    public bool $watchInteractive = false;

    /** Days of runs kept. */
    public int $keepDays = 30;

    /** Hours before a problem that hasn’t gone away is sent again; 0 sends it once. */
    public int $remindHours = 24;

    /** Minutes a run may take before it counts as stuck, unless it usually takes longer. */
    public int $stuckMinutes = 60;

    /**
     * Percent of PHP’s memory limit a run may use before its command is reported as near the limit, ahead of it being
     * killed for running out. 0 turns it off.
     */
    public int $memoryWarnPercent = 85;

    /**
     * Commands meant to run more than once at a time, which aren’t reported as overlapping. Craft’s `queue/run` takes
     * jobs one at a time, so several can run side by side.
     *
     * @var string[]
     */
    public array $allowOverlap = ['queue/run'];

    /**
     * Put the errors a failed run logged in alerts too. Off by default: logged messages can hold a site’s data, such as
     * customers’ details, and alerts often go to a shared channel. They’re on each command’s page either way, with
     * secrets masked, and email addresses masked in alerts.
     */
    public bool $logInAlerts = false;

    /**
     * Send slow runs and commands near their memory limit as well. Off by default, as nothing is broken yet: they show
     * on the utility page and dashboard widget.
     */
    public bool $alertWarnings = false;

    /**
     * Send “back to normal” when a command that was failing, stuck, missed or overlapping is fine again. Off by default:
     * alerts only go out when something is wrong.
     */
    public bool $alertRecovered = false;

    /**
     * Minutes between alerts: at most one goes out in that time, with everything found by then. `0` sends each check’s
     * alert as it’s found.
     */
    public int $alertGapMinutes = 60;

    /**
     * Runs of a command that must fail in a row before it’s sent, such as `2` for a command that talks to another
     * service and sometimes just times out. They show as failed either way.
     */
    public int $failuresBeforeAlert = 1;

    /**
     * Environments that send alerts, such as `production`, one a line or separated by commas. Others record runs and
     * show them, and only log what’s wrong. Empty sends from every environment.
     */
    public string $alertEnvironments = '';

    /** Send a summary of the week each Monday morning: what failed, was missed or is muted, and the slowest commands. */
    public bool $weeklySummary = false;

    /**
     * Options for some commands, by command or route, with `*` for any part: `failuresBeforeAlert`, and `emails`,
     * `chatWebhook` and `webhookUrl` to send their alerts somewhere else. Config file only.
     *
     * ```php
     * 'commands' => [
     *     'salesforce/*' => ['failuresBeforeAlert' => 3, 'emails' => 'dev@example.com'],
     * ],
     * ```
     *
     * @var array<string, array<string, mixed>>
     */
    public array $commands = [];

    /**
     * More regular expressions to mask in error and log messages before they’re saved, such as `/ACME-[0-9A-F]{32}/`,
     * on top of passwords, tokens, keys and credentials in URLs.
     *
     * @var string[]
     */
    public array $redact = [];

    /** Run the check, at most every five minutes, after control panel and site requests too. */
    public bool $checkFromWeb = true;

    /**
     * A site template for the HTML of alert emails, such as `_emails/cron-guard` or `_emails/cron-guard.mjml`. A `.mjml`
     * template is compiled as it’s sent, which needs the spatie/mjml-php package. Empty uses Cron Guard’s own.
     */
    public string $emailTemplate = '';

    /**
     * Lists set as text, one a line (the settings page’s Don’t watch), are split into their lines. Craft’s settings
     * page sets them as one string, which Craft makes a list of one; lists saved that way before are split too.
     */
    public function setAttributes($values, $safeOnly = true): void
    {
        parent::setAttributes($values, $safeOnly);
        foreach (['ignore', 'allowOverlap', 'redact'] as $name) {
            $this->$name = self::lines($this->$name);
        }
    }

    /**
     * @param string[]|string $value
     * @return string[]
     */
    public static function lines(array|string $value): array
    {
        $lines = [];
        foreach ((array)$value as $item) {
            foreach (preg_split('/\R/', (string)$item) as $line) {
                if (($line = trim($line)) !== '') {
                    $lines[] = $line;
                }
            }
        }

        return array_values(array_unique($lines));
    }

    /**
     * Whether alerts have somewhere to go: an email address, a chat webhook or a webhook.
     */
    public function hasChannels(): bool
    {
        return $this->emailList() || (string)App::parseEnv($this->chatWebhook) !== '' || (string)App::parseEnv($this->webhookUrl) !== '';
    }

    /**
     * Whether this environment sends alerts: every one when `alertEnvironments` is empty.
     */
    public function alertsFromHere(): bool
    {
        $allowed = array_map('strtolower', preg_split('/[\s,;]+/', (string)App::parseEnv($this->alertEnvironments), -1, PREG_SPLIT_NO_EMPTY));

        return !$allowed || in_array(strtolower((string)self::environment()), $allowed, true);
    }

    /**
     * This environment’s name, from `CRAFT_ENVIRONMENT` (or `ENVIRONMENT`). Not Craft’s own fallback to the host name,
     * which web requests have and cron’s commands don’t.
     */
    public static function environment(): ?string
    {
        $env = App::env('CRAFT_ENVIRONMENT') ?? App::env('ENVIRONMENT');

        return is_string($env) && $env !== '' ? $env : null;
    }

    /**
     * A command’s own options from `commands`, the first pattern that matches each option winning.
     *
     * @return array<string, mixed>
     */
    public function commandOptions(string $command, ?string $route = null): array
    {
        $options = [];
        $runs = Plugin::getInstance()->runs;
        foreach ($this->commands as $pattern => $own) {
            if (is_array($own) && $runs->isIgnored(array_filter([$command, $route]), [(string)$pattern])) {
                $options += $own;
            }
        }

        return $options;
    }

    /**
     * Valid email addresses in a list, one a line or separated by commas, with environment variables parsed.
     *
     * @return string[]
     */
    public static function parseEmails(string $emails): array
    {
        return array_values(array_filter(
            preg_split('/[\s,;]+/', (string)App::parseEnv($emails), -1, PREG_SPLIT_NO_EMPTY),
            fn($email) => filter_var($email, FILTER_VALIDATE_EMAIL),
        ));
    }

    /**
     * @return string[]
     */
    public function emailList(): array
    {
        return array_values(array_filter($this->splitEmails(), fn($email) => filter_var($email, FILTER_VALIDATE_EMAIL)));
    }

    /**
     * @return string[]
     */
    private function splitEmails(): array
    {
        return preg_split('/[\s,;]+/', (string)App::parseEnv($this->emails), -1, PREG_SPLIT_NO_EMPTY);
    }

    protected function defineRules(): array
    {
        return [
            [['emails', 'chatWebhook', 'webhookUrl', 'healthToken'], 'string'],
            [['emails'], function($attribute) {
                foreach ($this->splitEmails() as $email) {
                    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        $this->addError($attribute, "“{$email}” isn’t an email address.");
                    }
                }
            }],
            [['chatWebhook', 'webhookUrl'], function($attribute) {
                $url = (string)App::parseEnv($this->$attribute);
                if ($url !== '' && !preg_match('#^https?://#i', $url)) {
                    $this->addError($attribute, 'Enter a URL starting with https://.');
                }
            }],
            [['keepDays'], 'integer', 'min' => 1],
            [['remindHours', 'stuckMinutes'], 'integer', 'min' => 0],
            [['memoryWarnPercent'], 'integer', 'min' => 0, 'max' => 100],
            [['alertWarnings', 'alertRecovered'], 'boolean'],
            [['alertGapMinutes'], 'integer', 'min' => 0],
            [['failuresBeforeAlert'], 'integer', 'min' => 1],
            [['weeklySummary'], 'boolean'],
            [['alertEnvironments'], 'string'],
        ];
    }
}
