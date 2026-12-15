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
use craft\db\Query;
use craft\web\Controller;
use craft\web\View;
use suprim\cronguard\helpers\Redact;
use suprim\cronguard\Plugin;
use suprim\cronguard\services\Runs;
use yii\web\Response;

/**
 * Links in alerts that work without signing in: Mute for a day. Each is signed with the site’s security key.
 */
class LinksController extends Controller
{
    protected array|bool|int $allowAnonymous = ['mute'];

    /**
     * Asks, then mutes the command for a day. A GET only shows the question, so a mail scanner opening the link
     * doesn’t mute it.
     */
    public function actionMute(): Response
    {
        $signed = (string)($this->request->getParam('m') ?? '');
        $plugin = Plugin::getInstance();
        $id = $plugin->alerts->muteLinkCommand($signed);
        $command = $id !== null ? (new Query())->from(Runs::TABLE_COMMANDS)->where(['id' => $id])->one() : null;
        $until = null;
        if ($command && $this->request->getIsPost()) {
            $until = $plugin->checker->mute($id, true, 'day');
        }
        $this->response->setNoCacheHeaders();
        if (!$command) {
            $this->response->setStatusCode(410);
        }
        $this->response->format = Response::FORMAT_HTML;
        $this->response->data = Craft::$app->getView()->renderTemplate('cron-guard/_mute', [
            'command' => $command ? Redact::outgoing((string)$command['command']) : null,
            'until' => $until,
            'signed' => $signed,
            'siteName' => Craft::$app->getSystemName(),
        ], View::TEMPLATE_MODE_CP);

        return $this->response;
    }
}
