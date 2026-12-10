<?php

namespace suprim\cronguard\tests\Integration;

use Craft;
use craft\web\View;
use suprim\cronguard\tests\TestCase;
use suprim\cronguard\utilities\CronGuardUtility;

/**
 * The utility, a command’s runs and the settings page render.
 */
class PagesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
        Craft::$app->getCache()->delete('cron-guard:badge');
        // The pages’ forms carry a CSRF token, which needs a web request and response.
        $this->request = Craft::$app->getRequest();
        $this->response = Craft::$app->getResponse();
        Craft::$app->set('request', new class() extends \craft\console\Request {
            public string $csrfParam = 'CRAFT_CSRF_TOKEN';

            public function getCsrfToken(): string
            {
                return 'test';
            }
        });
        Craft::$app->set('response', new \craft\web\Response());
    }

    private mixed $request;
    private mixed $response;

    protected function tearDown(): void
    {
        Craft::$app->set('request', $this->request);
        Craft::$app->set('response', $this->response);
        parent::tearDown();
    }

    public function testUtilityAndCommandPage(): void
    {
        $failing = $this->every(300, 5);
        $failing[0]['exitCode'] = 1;
        $failing[0]['error'] = 'Feed timed out <script>';
        $id = $this->command($failing);
        $this->command([['ago' => 30]]);
        $this->command([['ago' => 30, 'exitCode' => null]]);

        $html = CronGuardUtility::html();
        // Or more, where the site has commands of its own that need a look.
        $this->assertMatchesRegularExpression('/(One command needs|\d+ commands need) a look\./', $html);
        $this->assertStringContainsString('every 5 minutes', $html);
        $this->assertStringContainsString('Learning: 1 of 4 runs', $html);
        $this->assertStringContainsString('Failed', $html);

        $html = CronGuardUtility::html($id);
        $this->assertStringContainsString('Failed (exit code 1)', $html);
        $this->assertStringContainsString('Feed timed out &lt;script&gt;', $html);
        $this->assertStringContainsString('Runs every 5 minutes.', $html);
        $this->assertGreaterThanOrEqual(1, CronGuardUtility::badgeCount());
    }

    public function testCommandPageOffersHowLong(): void
    {
        if (!Craft::$app->getDb()->columnExists(\suprim\cronguard\services\Runs::TABLE_COMMANDS, 'mutedUntil')) {
            $this->markTestSkipped('Run the 1.1.0 migration first.');
        }
        $runs = $this->every(300, 5);
        $runs[0]['exitCode'] = 1;
        $id = $this->command($runs);
        $html = CronGuardUtility::html($id);
        $this->assertStringContainsString('name="for"', $html);
        $this->assertStringContainsString('For a day', $html);

        \craft\helpers\Db::update(\suprim\cronguard\services\Runs::TABLE_COMMANDS, ['muted' => true, 'mutedUntil' => \craft\helpers\Db::prepareDateForDb(new \DateTime('+1 day'))], ['id' => $id]);
        $html = CronGuardUtility::html($id);
        $this->assertStringContainsString('Muted until', $html);
        $this->assertStringContainsString('Watch again', $html);
        $this->assertStringNotContainsString('name="for"', $html);
    }

    public function testSettingsPage(): void
    {
        $method = new \ReflectionMethod($this->plugin(), 'settingsHtml');
        try {
            $html = (string)$method->invoke($this->plugin());
        } catch (\Twig\Error\RuntimeError $e) {
            // Craft before 5.7 can’t render its env-variable fields outside a web request.
            if (str_contains($e->getMessage(), 'The directory does not exist')) {
                $this->markTestSkipped('This Craft version renders the settings page only in a web request.');
            }
            throw $e;
        }
        $this->assertStringContainsString('Slack, Discord or Teams', $html);
        $this->assertStringContainsString('chatWebhook', $html);
        $this->assertStringContainsString('migrate/*', $html);
        $this->assertStringContainsString('cron-guard/commands/test-alert', $html);
        $this->assertStringContainsString('name="alertWarnings"', $html);
        $this->assertStringContainsString('name="alertRecovered"', $html);

        $this->settings()->healthToken = 'cron-guard-test-token';
        $html = (string)$method->invoke($this->plugin());
        $url = \craft\helpers\UrlHelper::siteUrl(Craft::$app->getConfig()->getGeneral()->actionTrigger . '/cron-guard/health');
        $this->assertStringContainsString(htmlspecialchars($url), $html, 'The health URL on the site, not in the control panel.');
    }

    public function testWhatsSentSwitchesSave(): void
    {
        // As the settings page posts them, set the way Craft saves plugin settings.
        $this->settings()->setAttributes(['alertWarnings' => '1', 'alertRecovered' => ''], false);
        $this->assertTrue($this->settings()->alertWarnings);
        $this->assertFalse($this->settings()->alertRecovered);
        $this->assertTrue($this->settings()->validate(['alertWarnings', 'alertRecovered']));
    }
}
