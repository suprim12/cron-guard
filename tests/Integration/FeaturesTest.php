<?php

namespace suprim\cronguard\tests\Integration;

use Craft;
use craft\db\Query;
use craft\helpers\Db;
use DateTime;
use DateTimeZone;
use suprim\cronguard\services\Checker;
use suprim\cronguard\services\Runs;
use suprim\cronguard\tests\TestCase;

/**
 * 1.2.0: environments, failures in a row, commands’ own channels, mute links, heartbeats and the weekly summary.
 */
class FeaturesTest extends TestCase
{
    /** @var string[] Names this test claimed in the sent table, removed afterwards. */
    private array $sent = [];

    protected function tearDown(): void
    {
        if ($this->sent) {
            Db::delete(Runs::TABLE_SENT, ['name' => $this->sent]);
        }
        parent::tearDown();
    }

    private function failing(): array
    {
        $runs = $this->every(300, 5);
        $runs[0]['exitCode'] = 1;

        return $runs;
    }

    public function testOnlyFromSomeEnvironments(): void
    {
        $env = $_SERVER['CRAFT_ENVIRONMENT'] ?? null;
        $_SERVER['CRAFT_ENVIRONMENT'] = 'cron-guard-staging';
        try {
            $this->settings()->emails = 'alerts@example.com';
            $this->settings()->alertEnvironments = 'production';
            $id = $this->command($this->failing());
            $checker = $this->plugin()->checker;
            $this->assertNotNull($checker->check([$id]));
            $this->assertCount(0, $this->alerts, 'Not sent from staging, only logged.');

            $this->settings()->alertEnvironments = "production\ncron-guard-staging";
            $alert = $checker->check([$id]);
            $this->assertCount(1, $this->alerts, 'Sent once this environment may send.');
            $this->assertFalse($alert['problems'][0]['reminder']);
        } finally {
            if ($env === null) {
                unset($_SERVER['CRAFT_ENVIRONMENT']);
            } else {
                $_SERVER['CRAFT_ENVIRONMENT'] = $env;
            }
        }
    }

    public function testFailuresInARow(): void
    {
        $this->settings()->failuresBeforeAlert = 2;
        $checker = $this->plugin()->checker;
        $id = $this->command($this->failing());
        $this->assertSame(Checker::FAILING, $this->statusOf($id)['state'], 'Shown as failed either way.');
        $this->assertNull($checker->check([$id]), 'One failure isn’t sent.');

        $this->addRun($id, ['ago' => 0, 'exitCode' => 1]);
        $this->assertCount(1, $checker->check([$id])['problems'], 'Two in a row are.');
    }

    public function testFailuresInARowForSomeCommands(): void
    {
        $checker = $this->plugin()->checker;
        $id = $this->command($this->failing(), 'flaky-' . bin2hex(random_bytes(3)));
        $this->settings()->commands = [$this->statusOf($id)['command'] => ['failuresBeforeAlert' => 3]];
        $this->assertNull($checker->check([$id]));
        $other = $this->command($this->failing());
        $this->assertNotNull($checker->check([$other]), 'Others still go at the first failure.');
    }

    public function testCommandsWithTheirOwnChannels(): void
    {
        $own = $this->command($this->failing(), 'own-' . bin2hex(random_bytes(3)));
        $usual = $this->command($this->failing());
        $this->settings()->commands = ['cron-guard-test/own-*' => ['emails' => 'dev@example.com']];
        $this->plugin()->checker->check([$own, $usual]);

        $this->assertCount(2, $this->alerts, 'An alert each: the settings’ channels, and the command’s own.');
        $this->assertSame([$usual], array_column($this->alerts[0]->problems, 'id'));
        $this->assertSame([$own], array_column($this->alerts[1]->problems, 'id'));
    }

    public function testMuteLinks(): void
    {
        $id = $this->command($this->failing());
        $alerts = $this->plugin()->alerts;
        $url = $alerts->muteUrl($id);
        $this->assertStringContainsString('cron-guard/links/mute', $url);
        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame($id, $alerts->muteLinkCommand($query['m']));
        $this->assertNull($alerts->muteLinkCommand($query['m'] . 'x'), 'A changed link does nothing.');

        $this->plugin()->checker->check([$id]);
        $this->assertNotEmpty($this->alerts[0]->problems[0]['muteUrl']);
        $this->assertStringContainsString('Mute for a day', $alerts->emailHtml($this->alerts[0]));
    }

    public function testHeartbeats(): void
    {
        $name = 'cron-guard-test-' . bin2hex(random_bytes(3));
        $id = $this->plugin()->runs->recordHeartbeat($name, 1, 2.5, 'Backup failed: password=hunter2');
        $this->commandIds[] = $id;
        $command = (new Query())->from(Runs::TABLE_COMMANDS)->where(['id' => $id])->one();
        $this->assertSame('heartbeat:' . $name, $command['command']);
        $status = $this->statusOf($id);
        $this->assertSame(Checker::FAILING, $status['state']);
        $this->assertStringContainsString('password=••••', $status['message'], 'Masked like a command’s error.');
        $this->assertSame(2500, (int)$status['lastRun']['durationMs']);
    }

    public function testWeeklySummary(): void
    {
        if (!Craft::$app->getDb()->tableExists(Runs::TABLE_SENT)) {
            $this->markTestSkipped('Run the 1.2.0 migration first.');
        }
        $checker = $this->plugin()->checker;
        $id = $this->command($this->failing(), 'weekly-' . bin2hex(random_bytes(3)));
        [$subject, $text] = $checker->summary(time());
        $this->assertStringStartsWith('Cron Guard’s week on', $subject);
        $this->assertStringContainsString('cron-guard-test/weekly-', $text);
        $this->assertStringContainsString('1 of 5 runs', $text);

        // A Monday morning well in the future, so it can’t be one the site has already claimed.
        $monday = (new DateTime('2031-01-06 09:00', new DateTimeZone(Craft::$app->getTimeZone())))->getTimestamp();
        $this->sent[] = 'summary:2031-W02';
        $this->assertFalse($checker->sendSummaryIfDue($monday), 'Off unless weeklySummary is on.');
        $this->settings()->weeklySummary = true;
        $this->assertFalse($checker->sendSummaryIfDue($monday - 2 * 3600), 'Not before 8am.');
        $this->assertTrue($checker->sendSummaryIfDue($monday));
        $this->assertFalse($checker->sendSummaryIfDue($monday + 600), 'Once a week.');
        $this->assertTrue($this->alerts[count($this->alerts) - 1]->summary);
    }
}
