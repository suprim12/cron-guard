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
use craft\helpers\App;
use craft\helpers\UrlHelper;
use craft\web\View;
use suprim\cronguard\events\AlertEvent;
use suprim\cronguard\helpers\Redact;
use suprim\cronguard\models\Settings;
use suprim\cronguard\Plugin;
use Throwable;
use yii\base\Component;

/**
 * Sends alerts by email, to a Slack, Discord or Teams channel, and to a webhook.
 */
class Alerts extends Component
{
    /**
     * Before an alert is sent. Set `$event->handled` to send it your own way instead.
     */
    public const EVENT_BEFORE_SEND = 'beforeSend';

    /** @var callable|null A Guzzle handler for the requests, for tests. */
    public mixed $httpHandler = null;

    /** Signed mute links in alerts work for this long. */
    private const MUTE_LINK_SECONDS = 7 * 86400;

    /**
     * Whether alerts have somewhere to go besides the log, from this environment: an email address, a chat channel or
     * a webhook.
     */
    public function hasChannels(): bool
    {
        $settings = Plugin::getInstance()->getSettings();

        return $settings->alertsFromHere() && $settings->hasChannels();
    }

    /**
     * Sends an alert to every channel set up, and returns what each answered: true, or the error. Commands with their
     * own `emails`, `chatWebhook` or `webhookUrl` in `commands` go there instead, in an alert of their own. Nothing is
     * sent from environments not in `alertEnvironments`, other than a test: it’s logged.
     *
     * @param array{problems: array<int, array<string, mixed>>, recovered: array<int, array<string, mixed>>, stopped: bool} $alert
     * @return array<string, true|string>
     */
    public function send(array $alert, bool $test = false): array
    {
        $settings = Plugin::getInstance()->getSettings();
        if (!$test && !$settings->alertsFromHere()) {
            Craft::warning('Not sent from the ' . (Settings::environment() ?? 'unnamed') . ' environment (alertEnvironments): ' . $this->subject($alert) . "\n" . $this->text($alert), 'cron-guard');

            return [];
        }
        foreach ($alert['problems'] as &$problem) {
            $problem['muteUrl'] = isset($problem['id']) ? $this->muteUrl((int)$problem['id']) : null;
        }
        unset($problem);

        $results = [];
        foreach ($this->route($alert) as [$channels, $part]) {
            foreach ($this->deliver($part, $channels, $test) as $channel => $result) {
                $key = $channel;
                for ($n = 2; isset($results[$key]); $n++) {
                    $key = "$channel ($n)";
                }
                $results[$key] = $result;
            }
        }

        return $results;
    }

    /**
     * The alert split by where each command’s alerts go: the settings’ channels, or a command’s own from `commands`.
     * The settings’ channels come first, and get “cron has stopped” and a test.
     *
     * @param array{problems: array<int, array<string, mixed>>, recovered: array<int, array<string, mixed>>, stopped: bool} $alert
     * @return array<int, array{0: array<string, string>, 1: array{problems: array<int, array<string, mixed>>, recovered: array<int, array<string, mixed>>, stopped: bool}}>
     */
    private function route(array $alert): array
    {
        $settings = Plugin::getInstance()->getSettings();
        $default = ['emails' => $settings->emails, 'chatWebhook' => $settings->chatWebhook, 'webhookUrl' => $settings->webhookUrl];
        $groups = [];
        $key = fn(array $channels) => md5(serialize($channels));
        $groups[$key($default)] = [$default, ['problems' => [], 'recovered' => [], 'stopped' => $alert['stopped']]];
        foreach (['problems', 'recovered'] as $kind) {
            foreach ($alert[$kind] as $item) {
                $own = array_intersect_key($settings->commandOptions((string)$item['command'], $item['route'] ?? null), $default);
                $channels = array_map('strval', $own) + $default;
                $k = $key($channels);
                $groups[$k] ??= [$channels, ['problems' => [], 'recovered' => [], 'stopped' => false]];
                $groups[$k][1][$kind][] = $item;
            }
        }
        $first = array_shift($groups);
        $groups = array_filter($groups, fn($group) => $group[1]['problems'] || $group[1]['recovered']);
        // The settings’ own alert only goes when it has something in it, cron stopping, or it’s a test.
        if ($first[1]['problems'] || $first[1]['recovered'] || $first[1]['stopped'] || (!$alert['problems'] && !$alert['recovered'])) {
            array_unshift($groups, $first);
        }

        return array_values($groups);
    }

    /**
     * Sends one alert to some channels.
     *
     * @param array{problems: array<int, array<string, mixed>>, recovered: array<int, array<string, mixed>>, stopped: bool} $alert
     * @param array<string, string> $channels emails, chatWebhook and webhookUrl.
     * @return array<string, true|string>
     */
    private function deliver(array $alert, array $channels, bool $test): array
    {
        $alert['problems'] = array_map([$this, 'outgoing'], $alert['problems']);
        $alert['recovered'] = array_map([$this, 'outgoing'], $alert['recovered']);
        $event = new AlertEvent([
            'problems' => $alert['problems'],
            'recovered' => $alert['recovered'],
            'stopped' => $alert['stopped'],
            'test' => $test,
            'subject' => $this->subject($alert, $test),
            'text' => $this->text($alert, $test),
        ]);

        return $this->deliverEvent($event, $channels);
    }

    /**
     * Sends the weekly summary to the settings’ channels, from environments that send alerts.
     *
     * @return array<string, true|string>
     */
    public function sendSummary(string $subject, string $text): array
    {
        $settings = Plugin::getInstance()->getSettings();
        if (!$settings->alertsFromHere()) {
            return [];
        }

        return $this->deliverEvent(
            new AlertEvent(['subject' => $subject, 'text' => $text, 'summary' => true]),
            ['emails' => $settings->emails, 'chatWebhook' => $settings->chatWebhook, 'webhookUrl' => $settings->webhookUrl],
        );
    }

    /**
     * @param array<string, string> $channels emails, chatWebhook and webhookUrl.
     * @return array<string, true|string>
     */
    private function deliverEvent(AlertEvent $event, array $channels): array
    {
        $this->trigger(self::EVENT_BEFORE_SEND, $event);
        if ($event->handled) {
            return ['Your event handler' => true];
        }

        $results = [];
        if ($emails = Settings::parseEmails($channels['emails'])) {
            $results['Email'] = $this->attempt(fn() => $this->email($emails, $event));
        }
        if ($url = (string)App::parseEnv($channels['chatWebhook'])) {
            $results['Chat'] = $this->attempt(fn() => $this->post($url, $this->chatPayload($url, $event)));
        }
        if ($url = (string)App::parseEnv($channels['webhookUrl'])) {
            $results['Webhook'] = $this->attempt(fn() => $this->post($url, $this->webhookPayload($event)));
        }
        if (!$results) {
            // Nowhere to send it: the log at least has it.
            Craft::warning($event->subject . "\n" . $event->text, 'cron-guard');
        }
        foreach ($results as $channel => $result) {
            if ($result !== true) {
                Craft::error("Cron Guard couldn’t send an alert by $channel: $result", 'cron-guard');
            }
        }

        return $results;
    }

    /**
     * A link that mutes a command for a day without signing in, signed with the site’s security key and good for a
     * week. It asks before muting, so a mail scanner that follows links doesn’t mute anything.
     */
    public function muteUrl(int $commandId): string
    {
        $signed = Craft::$app->getSecurity()->hashData((string)json_encode(['id' => $commandId, 'exp' => time() + self::MUTE_LINK_SECONDS]));
        // URL-safe, so nothing between the email and the site can change it.
        $signed = rtrim(strtr(base64_encode($signed), '+/', '-_'), '=');

        return UrlHelper::siteUrl(Craft::$app->getConfig()->getGeneral()->actionTrigger . '/cron-guard/links/mute', ['m' => $signed]);
    }

    /**
     * The command a mute link is for, or null when it’s been changed or is too old.
     */
    public function muteLinkCommand(string $signed): ?int
    {
        $decoded = base64_decode(strtr($signed, '-_', '+/'), true);
        $data = $decoded !== false ? Craft::$app->getSecurity()->validateData($decoded) : false;
        $data = is_string($data) ? json_decode($data, true) : null;
        if (!is_array($data) || !isset($data['id'], $data['exp']) || (int)$data['exp'] < time()) {
            return null;
        }

        return (int)$data['id'];
    }

    /**
     * A command’s status as it may leave the server: secrets and email addresses masked in its name, message and log
     * (runs recorded before 1.1.0 weren’t masked as they were saved), and no log unless `logInAlerts` is on.
     *
     * @param array<string, mixed> $status
     * @return array<string, mixed>
     */
    public function outgoing(array $status): array
    {
        $status['command'] = Redact::outgoing((string)$status['command']);
        $status['message'] = Redact::outgoing((string)$status['message']);
        $status['log'] = Plugin::getInstance()->getSettings()->logInAlerts
            ? array_map(fn($entry) => ['message' => Redact::outgoing((string)$entry['message'])] + $entry, $status['log'] ?? [])
            : [];

        return $status;
    }

    /**
     * A test alert, from the settings page.
     *
     * @return array<string, true|string>
     */
    public function sendTest(): array
    {
        return $this->send(['problems' => [], 'recovered' => [], 'stopped' => false], true);
    }

    /**
     * @param array{problems: array<int, array<string, mixed>>, recovered: array<int, array<string, mixed>>, stopped: bool} $alert
     */
    public function subject(array $alert, bool $test = false): string
    {
        $site = $this->siteName();
        if ($test) {
            return "Cron Guard test alert from $site";
        }
        if ($alert['stopped']) {
            return "Cron isn’t running on $site";
        }
        $count = count($alert['problems']);
        if ($count === 1) {
            $problem = $alert['problems'][0];

            return sprintf('%s %s on %s', $problem['command'], $this->stateWord($problem['state']), $site);
        }
        if ($count > 1) {
            return "$count scheduled commands need a look on $site";
        }

        return count($alert['recovered']) === 1
            ? sprintf('%s is back to normal on %s', $alert['recovered'][0]['command'], $site)
            : sprintf('%d scheduled commands are back to normal on %s', count($alert['recovered']), $site);
    }

    /**
     * @param array{problems: array<int, array<string, mixed>>, recovered: array<int, array<string, mixed>>, stopped: bool} $alert
     */
    public function text(array $alert, bool $test = false): string
    {
        if ($test) {
            return "This is a test from Cron Guard on {$this->siteName()}. Alerts about scheduled commands will arrive here.\n\n" . $this->link();
        }
        $checker = Plugin::getInstance()->checker;
        $lines = [];
        if ($alert['stopped']) {
            $lines[] = 'None of the scheduled commands have run when they usually do, so cron itself has most likely stopped: check the server’s crontab, or the scheduler on your host.';
            $lines[] = '';
        }
        foreach ($alert['problems'] as $problem) {
            $line = sprintf('✗ %s %s', $problem['command'], $problem['message']);
            if (!empty($problem['reminder'])) {
                $line .= ' (still)';
            }
            if ($this->saysLastOk($problem)) {
                $line .= sprintf('. Last ran fine %s ago.', $checker->duration(time() - $checker->timestamp($problem['lastOk']['startedAt'])));
            } elseif ($problem['state'] !== Checker::OVERDUE && $problem['state'] !== Checker::SLOW) {
                $line .= '.';
            }
            $lines[] = $line;
            foreach ($this->logLines($problem) as $logged) {
                $lines[] = '    Logged: ' . $logged;
            }
        }
        foreach ($alert['recovered'] as $recovered) {
            $lines[] = sprintf('✓ %s is running normally again.', $recovered['command']);
        }
        $lines[] = '';
        $lines[] = $this->link();

        return implode("\n", $lines);
    }

    /**
     * Whether a problem’s alert says when it last ran fine: not for ones about it running, or how its last run went.
     *
     * @param array<string, mixed> $status
     */
    private function saysLastOk(array $status): bool
    {
        return !empty($status['lastOk']) && in_array($status['state'], [Checker::FAILING, Checker::STUCK], true);
    }

    /**
     * The last few errors a failed run logged, a line each, for alerts.
     *
     * @param array<string, mixed> $status
     * @return string[]
     */
    public function logLines(array $status, int $count = 3): array
    {
        $errors = array_filter($status['log'] ?? [], fn($entry) => $entry['level'] === 'error');
        $entries = array_slice($errors ?: ($status['log'] ?? []), -$count);

        return array_map(fn($entry) => mb_strimwidth(preg_replace('/\s+/', ' ', $entry['message']), 0, 300, '…'), $entries);
    }

    /**
     * @param string[] $emails
     */
    private function email(array $emails, AlertEvent $event): void
    {
        $sent = Craft::$app->getMailer()->compose()
            ->setTo($emails)
            ->setSubject($event->subject)
            ->setTextBody($event->text)
            ->setHtmlBody($event->summary ? $this->summaryHtml($event) : $this->emailHtml($event))
            ->send();
        if (!$sent) {
            throw new \RuntimeException('Craft’s mailer didn’t send it; check Settings → Email.');
        }
    }

    /**
     * The weekly summary’s HTML: its text, in the same look as alerts.
     */
    private function summaryHtml(AlertEvent $event): string
    {
        $lines = array_map(fn($line) => htmlspecialchars($line, ENT_QUOTES), explode("\n", $event->text));

        return '<!doctype html><html><body style="margin:0;padding:32px 16px;background:#eef1f0;">'
            . '<div style="max-width:600px;margin:0 auto;background:#fff;border-radius:16px;padding:28px;font:15px/1.6 -apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;color:#1f2933;">'
            . '<p style="margin:0 0 12px;color:#0f766e;font-size:13px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;">Cron Guard · ' . htmlspecialchars($this->siteName(), ENT_QUOTES) . '</p>'
            . '<h1 style="margin:0 0 16px;font-size:20px;line-height:1.3;">' . htmlspecialchars($event->subject, ENT_QUOTES) . '</h1>'
            . '<div style="white-space:pre-wrap;">' . implode('<br>', $lines) . '</div>'
            . '</div></body></html>';
    }

    /**
     * The email’s HTML: the site’s own template when `emailTemplate` is set, or Cron Guard’s. A site template that
     * fails falls back to Cron Guard’s, so the alert still goes out.
     */
    public function emailHtml(AlertEvent $event): string
    {
        $variables = $this->emailVariables($event);
        $view = Craft::$app->getView();
        $template = trim(Plugin::getInstance()->getSettings()->emailTemplate);
        if ($template !== '') {
            try {
                $html = $view->renderTemplate($template, $variables, View::TEMPLATE_MODE_SITE);
                if (str_ends_with(strtolower($template), '.mjml')) {
                    $html = $this->compileMjml($html);
                }

                return $html;
            } catch (Throwable $e) {
                Craft::error("Cron Guard couldn’t use the email template “{$template}”, so sent its own: {$e->getMessage()}", 'cron-guard');
            }
        }

        return $view->renderTemplate('cron-guard/_email', $variables, View::TEMPLATE_MODE_CP);
    }

    /**
     * What email templates get: the alert, with each command’s status in words.
     *
     * @return array<string, mixed>
     */
    public function emailVariables(AlertEvent $event): array
    {
        $checker = Plugin::getInstance()->checker;
        $item = fn(array $status) => [
            'command' => $status['command'],
            'state' => $status['state'],
            'label' => match ($status['state']) {
                Checker::FAILING => 'Failed',
                Checker::STUCK => 'Stuck',
                Checker::OVERDUE => 'Missed',
                Checker::SLOW => 'Slow',
                Checker::OVERLAPPING => 'Overlapping',
                Checker::MEMORY => 'Memory',
                default => 'OK',
            },
            'message' => $status['message'],
            'reminder' => !empty($status['reminder']),
            'every' => $status['interval'] !== null ? $checker->every($status['interval']) : null,
            'lastOkAgo' => $this->saysLastOk($status)
                ? $checker->duration(time() - $checker->timestamp($status['lastOk']['startedAt']))
                : null,
            'warning' => in_array($status['state'], Checker::WARNINGS, true),
            'log' => $this->logLines($status),
            'muteUrl' => $status['muteUrl'] ?? null,
        ];
        $problems = array_map($item, $event->problems);

        return [
            'subject' => $event->subject,
            'text' => $event->text,
            'preview' => $event->test ? 'A test from Cron Guard.' : implode(' ', array_map(fn($p) => "{$p['command']} {$p['message']}.", $problems)),
            'problems' => $problems,
            'recovered' => array_map($item, $event->recovered),
            'stopped' => $event->stopped,
            'test' => $event->test,
            'siteName' => $this->siteName(),
            // Which install sent it, such as staging or production, when they share a name.
            'host' => (string)parse_url(UrlHelper::siteUrl(), PHP_URL_HOST),
            'url' => $this->link(),
        ];
    }

    /**
     * Turns MJML into HTML with spatie/mjml-php, which runs the mjml npm package with Node.
     */
    private function compileMjml(string $mjml): string
    {
        $class = 'Spatie\\Mjml\\Mjml';
        if (!class_exists($class)) {
            throw new \RuntimeException('A .mjml template needs spatie/mjml-php (composer require spatie/mjml-php, and npm install mjml). Or compile it to HTML and use that.');
        }

        return $class::new()->toHtml($mjml);
    }

    /**
     * Slack and Teams’ older connectors read `text`, Discord reads `content`, and Teams workflows read an Adaptive Card.
     *
     * @return array<string, mixed>
     */
    private function chatPayload(string $url, AlertEvent $event): array
    {
        $message = "*{$event->subject}*\n{$event->text}";
        $host = (string)parse_url($url, PHP_URL_HOST);
        if (str_ends_with($host, 'discord.com') || str_ends_with($host, 'discordapp.com')) {
            // Error and log messages are the site’s data: an @everyone in one mustn’t ping the channel.
            return ['content' => mb_substr(str_replace('*', '**', $message), 0, 2000), 'allowed_mentions' => ['parse' => []]];
        }
        if (str_ends_with($host, '.logic.azure.com') || str_ends_with($host, '.powerplatform.com') || str_ends_with($host, '.powerautomate.com')) {
            return [
                'type' => 'message',
                'attachments' => [[
                    'contentType' => 'application/vnd.microsoft.card.adaptive',
                    'content' => [
                        '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                        'type' => 'AdaptiveCard',
                        'version' => '1.4',
                        // A block a line: Teams joins lines within a block into one paragraph.
                        'body' => [
                            ['type' => 'TextBlock', 'text' => $event->subject, 'weight' => 'Bolder', 'wrap' => true],
                            ...array_map(
                                fn($line) => ['type' => 'TextBlock', 'text' => $line, 'wrap' => true, 'spacing' => 'Small'],
                                array_values(array_filter(explode("\n", $event->text), fn($line) => trim($line) !== '')),
                            ),
                        ],
                    ],
                ]],
            ];
        }

        // Slack reads <!channel>, <@user> and <url|text> in text, so an error or log message could ping the channel or
        // add a link: &, < and > are escaped, as Slack asks.
        return ['text' => '*' . $this->slackEscape($event->subject) . "*\n" . $this->slackEscape($event->text)];
    }

    private function slackEscape(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }

    /**
     * @return array<string, mixed>
     */
    private function webhookPayload(AlertEvent $event): array
    {
        $item = fn(array $status) => [
            'command' => $status['command'],
            'state' => $status['state'],
            'message' => $status['message'],
            'reminder' => !empty($status['reminder']),
            'lastStartedAt' => $status['lastStart'] ? gmdate('c', $status['lastStart']) : null,
            'intervalSeconds' => $status['interval'],
            'log' => $status['log'] ?? [],
            'muteUrl' => $status['muteUrl'] ?? null,
        ];

        return [
            'site' => $this->siteName(),
            'url' => $this->link(),
            'test' => $event->test,
            'summary' => $event->summary,
            'stopped' => $event->stopped,
            'subject' => $event->subject,
            'text' => $event->text,
            'problems' => array_map($item, $event->problems),
            'recovered' => array_map($item, $event->recovered),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function post(string $url, array $payload): void
    {
        $config = ['timeout' => 10, 'connect_timeout' => 5];
        if ($this->httpHandler !== null) {
            $config['handler'] = $this->httpHandler;
        }
        Craft::createGuzzleClient($config)->post($url, ['json' => $payload]);
    }

    /**
     * @return true|string
     */
    private function attempt(callable $send): bool|string
    {
        try {
            $send();

            return true;
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }

    private function stateWord(string $state): string
    {
        return match ($state) {
            Checker::FAILING => 'failed',
            Checker::STUCK => 'is stuck',
            Checker::OVERDUE => 'hasn’t run',
            Checker::SLOW => 'ran slow',
            Checker::OVERLAPPING => 'is running more than once',
            Checker::MEMORY => 'is near its memory limit',
            default => $state,
        };
    }

    private function siteName(): string
    {
        return (string)(Craft::$app->getSystemName() ?: parse_url(UrlHelper::baseSiteUrl(), PHP_URL_HOST));
    }

    private function link(): string
    {
        return UrlHelper::cpUrl('utilities/cron-guard');
    }
}
