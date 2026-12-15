<?php
/**
 * Cron Guard plugin for Craft CMS
 *
 * @link      https://suprim.com.au
 * @author suprim <support@suprim.com.au> <https://suprim.com.au>
 * @copyright Copyright (c) 2026 suprim
 */

namespace suprim\cronguard\controllers;

use Craft;
use craft\helpers\App;
use craft\web\Controller;
use suprim\cronguard\helpers\Redact;
use suprim\cronguard\Plugin;
use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The health URL for uptime monitors, with the token as `?cronGuardToken=` (Craft keeps `?token=` for its own) or an
 * `X-Cron-Guard-Token` header: 200 while every command is fine, 503 when one isn’t.
 * It also runs the check, so alerts still go out on a site nobody visits.
 */
class HealthController extends Controller
{
    protected array|bool|int $allowAnonymous = ['index', 'ping'];
    public $enableCsrfValidation = false;

    public function actionIndex(): Response
    {
        $this->checkToken();

        $checker = Plugin::getInstance()->checker;
        $checker->checkIfDue();
        $statuses = $checker->statuses();
        $problems = array_values(array_filter($statuses, fn($s) => $checker->isAlerted($s)));

        $response = $this->asJson([
            'status' => $problems ? 'problem' : 'ok',
            // Masked, as anyone with the token sees it.
            'problems' => array_map(fn($s) => ['command' => Redact::outgoing($s['command']), 'state' => $s['state'], 'message' => Redact::outgoing($s['message'])], $problems),
            'commands' => array_map(fn($s) => [
                'command' => Redact::outgoing($s['command']),
                'state' => $s['state'],
                'lastStartedAt' => $s['lastStart'] ? gmdate('c', $s['lastStart']) : null,
            ], $statuses),
        ]);
        $response->setStatusCode($problems ? 503 : 200);
        $this->response->setNoCacheHeaders();

        return $response;
    }

    /**
     * A heartbeat from a job that isn’t a Craft command, such as a backup script, when it finishes:
     * `?name=db-backup&cronGuardToken=…`, with `code` (its exit code, 0 by default), `seconds` (how long it took) and
     * `error` if you like. It’s watched like a command: its schedule is learnt, and it’s reported when it fails or
     * stops calling.
     */
    public function actionPing(): Response
    {
        $this->checkToken();
        $name = trim((string)($this->request->getParam('name') ?? ''));
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,99}$/', $name)) {
            throw new BadRequestHttpException('Give it a name: letters, numbers, dots, dashes, underscores and slashes, up to 100.');
        }
        $code = $this->request->getParam('code');
        $seconds = $this->request->getParam('seconds');
        $error = $this->request->getParam('error');
        Plugin::getInstance()->runs->recordHeartbeat(
            $name,
            is_numeric($code) ? (int)$code : 0,
            is_numeric($seconds) ? (float)$seconds : null,
            is_string($error) ? mb_substr($error, 0, 2000) : null,
        );
        $this->response->setNoCacheHeaders();

        return $this->asJson(['ok' => true]);
    }

    private function checkToken(): void
    {
        $token = (string)App::parseEnv(Plugin::getInstance()->getSettings()->healthToken);
        $given = $this->request->getQueryParam('cronGuardToken') ?? $this->request->getHeaders()->get('X-Cron-Guard-Token', '');
        $given = is_string($given) ? $given : '';
        if ($token === '' || !hash_equals($token, $given)) {
            throw new NotFoundHttpException();
        }
    }
}
