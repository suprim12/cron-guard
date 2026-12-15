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
use craft\helpers\Db;
use craft\web\Controller;
use suprim\cronguard\Plugin;
use suprim\cronguard\services\Runs;
use yii\web\BadRequestHttpException;
use yii\web\Response;

/**
 * The utility’s buttons: run the check, mute, forget, and the settings page’s test alert.
 */
class CommandsController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePostRequest();
        $this->requirePermission('utility:cron-guard');

        return true;
    }

    public function actionCheck(): Response
    {
        $checker = Plugin::getInstance()->checker;
        $checker->resetDue();
        $alert = $checker->check();
        if ($alert === false) {
            $this->setFailFlash(Craft::t('cron-guard', 'Another check is running. Try again in a moment.'));
        } else {
            $this->setSuccessFlash($alert ? Craft::t('cron-guard', 'Checked, and sent an alert.') : Craft::t('cron-guard', 'Checked: nothing new to send.'));
        }

        return $this->redirectToPostedUrl();
    }

    public function actionMute(): Response
    {
        $muted = (bool)$this->request->getRequiredBodyParam('muted');
        // For a while (`hour`, `day`, `week`), or until it’s turned off.
        $until = Plugin::getInstance()->checker->mute((int)$this->request->getRequiredBodyParam('id'), $muted, (string)$this->request->getBodyParam('for', ''));
        $this->setSuccessFlash(match (true) {
            !$muted => Craft::t('cron-guard', 'Command watched again.'),
            $until !== null => Craft::t('cron-guard', 'Command muted until {date}.', ['date' => Craft::$app->getFormatter()->asDatetime($until, 'short')]),
            default => Craft::t('cron-guard', 'Command muted.'),
        });

        return $this->redirectToPostedUrl();
    }

    public function actionForget(): Response
    {
        Db::delete(Runs::TABLE_COMMANDS, ['id' => $this->request->getRequiredBodyParam('id')]);
        Craft::$app->getCache()->delete('cron-guard:badge');
        $this->setSuccessFlash(Craft::t('cron-guard', 'Command and its runs forgotten.'));

        return $this->redirect('utilities/cron-guard');
    }

    /**
     * Don’t watch: adds the command to the Don’t watch list, and forgets it and its runs.
     */
    public function actionIgnore(): Response
    {
        $this->requireAdmin(false);
        $id = (int)$this->request->getRequiredBodyParam('id');
        $command = (new Query())->from(Runs::TABLE_COMMANDS)->where(['id' => $id])->one();
        if (!$command) {
            throw new BadRequestHttpException('No such command.');
        }
        $settings = Plugin::getInstance()->getSettings();
        if (!$this->saveSettings(['ignore' => [...$settings->ignore, $command['command']]])) {
            $this->setFailFlash(Craft::t('cron-guard', 'Couldn’t save the Don’t watch list.'));
            return $this->redirectToPostedUrl();
        }
        Db::delete(Runs::TABLE_COMMANDS, ['id' => $id]);
        Craft::$app->getCache()->delete('cron-guard:badge');
        $this->setSuccessFlash(Craft::t('cron-guard', 'No longer watched.'));

        return $this->redirect('utilities/cron-guard');
    }

    /**
     * Runs every…: a fixed schedule for the command, rather than one learnt from its runs. Empty goes back to learning.
     */
    public function actionSchedule(): Response
    {
        $this->requireAdmin(false);
        $id = (int)$this->request->getRequiredBodyParam('id');
        $command = (new Query())->from(Runs::TABLE_COMMANDS)->where(['id' => $id])->one();
        if (!$command) {
            throw new BadRequestHttpException('No such command.');
        }
        $every = (int)$this->request->getBodyParam('every', 0);
        $unit = ['minutes' => 60, 'hours' => 3600, 'days' => 86400][(string)$this->request->getBodyParam('unit')] ?? 60;
        $schedules = Plugin::getInstance()->getSettings()->schedules;
        if ($every > 0) {
            $schedules[$command['command']] = $every * $unit;
        } else {
            unset($schedules[$command['command']]);
        }
        if (!$this->saveSettings(['schedules' => $schedules])) {
            $this->setFailFlash(Craft::t('cron-guard', 'Couldn’t save the schedule.'));
        } else {
            $this->setSuccessFlash($every > 0 ? Craft::t('cron-guard', 'Schedule saved.') : Craft::t('cron-guard', 'Its schedule is learnt from its runs again.'));
        }

        return $this->redirectToPostedUrl();
    }

    /**
     * Saves some settings on top of what’s saved, leaving the config file’s out of the project config.
     *
     * @param array<string, mixed> $changes
     */
    private function saveSettings(array $changes): bool
    {
        $plugin = Plugin::getInstance();
        $saved = Craft::$app->getProjectConfig()->get('plugins.' . $plugin->handle . '.settings');

        return Craft::$app->getPlugins()->savePluginSettings($plugin, array_merge(is_array($saved) ? $saved : [], $changes));
    }

    public function actionTestAlert(): Response
    {
        $this->requireAdmin(false);
        $results = Plugin::getInstance()->alerts->sendTest();
        if (!$results) {
            $this->setFailFlash(Craft::t('cron-guard', 'Save an email address or webhook first.'));
        } elseif (in_array(true, $results, true) && count(array_filter($results, fn($r) => $r !== true)) === 0) {
            $this->setSuccessFlash(Craft::t('cron-guard', 'Test alert sent to {channels}.', ['channels' => implode(', ', array_keys($results))]));
        } else {
            $this->setFailFlash(implode(' ', array_map(fn($channel, $result) => $result === true ? "$channel: sent." : "$channel: $result", array_keys($results), $results)));
        }

        return $this->redirectToPostedUrl();
    }
}
