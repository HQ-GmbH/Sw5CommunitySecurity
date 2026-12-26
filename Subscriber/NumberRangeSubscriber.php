<?php

declare(strict_types=1);

/*
 * This file is part of Sw5CommunitySecurity.
 *
 * (c) HQ GmbH <https://www.hqgmbh.de>
 *
 * Licensed under the GNU General Public License v3.0.
 * See the LICENSE file distributed with this source code.
 */

namespace Sw5CommunitySecurity\Subscriber;

use Doctrine\DBAL\Connection;
use Enlight\Event\SubscriberInterface;
use Enlight_Controller_ActionEventArgs;
use Enlight_Event_EventArgs;
use Sw5CommunitySecurity\Components\Compat\ActionEvent;
use Sw5CommunitySecurity\Components\Config\DefaultShopConfigSource;
use Sw5CommunitySecurity\Components\Database\RowReader;
use Sw5CommunitySecurity\Components\Messages\MessageFormatter;
use Sw5CommunitySecurity\Components\NumberRange\NumberChange;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Module "Number ranges" (plugin setting "numberRangeGuardEnabled", default
 * on): no number is used twice.
 *
 * The checkout locks a number range while it counts up (NumberRangeIncrementer).
 * Two backend actions read the number and write it back without that lock:
 * saving the number ranges (Config::saveValuesAction) and converting a
 * canceled order (CanceledOrder::convertOrderAction). Both run inside a
 * transaction here that locks the row first; it ends after the action.
 */
final class NumberRangeSubscriber implements SubscriberInterface
{
    private const REPOSITORY = 'number';

    private const ORDER_RANGE = 'invoice';

    /**
     * @readonly
     */
    private DefaultShopConfigSource $config;

    /**
     * @readonly
     */
    private RowReader $rows;

    /**
     * @readonly
     */
    private MessageFormatter $formatter;

    /**
     * @readonly
     */
    private ContainerInterface $container;

    /**
     * @readonly
     */
    private string $viewsDirectory;

    private ?Connection $locked = null;

    public function __construct(DefaultShopConfigSource $config, RowReader $rows, MessageFormatter $formatter, ContainerInterface $container, string $pluginDirectory)
    {
        $this->config = $config;
        $this->rows = $rows;
        $this->formatter = $formatter;
        $this->container = $container;
        $this->viewsDirectory = rtrim($pluginDirectory, '/') . '/Resources/views/';
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'Enlight_Controller_Action_PostDispatchSecure_Backend_Config' => 'onBackendView',
            'Enlight_Controller_Action_Backend_Config_saveValues' => 'onSave',
            'Enlight_Controller_Action_Backend_CanceledOrder_convertOrder' => 'onConvertOrder',
            'Enlight_Controller_Action_PostDispatch_Backend_Config' => 'commit',
            'Enlight_Controller_Action_PostDispatch_Backend_CanceledOrder' => 'commit',
            // An exception in the action leads to the error controller.
            'Enlight_Controller_Action_PreDispatch_Backend_Error' => 'rollBack',
        ];
    }

    /**
     * The form sends the number it was opened with.
     */
    public function onBackendView(Enlight_Controller_ActionEventArgs $args): void
    {
        $view = $args->getSubject()->View();
        if ($view === null || strtolower((string) $args->getRequest()->getActionName()) !== 'load') {
            return;
        }

        $view->addTemplateDir($this->viewsDirectory);
        $view->extendsTemplate('backend/sw5cs_number_range/model.js');
    }

    public function onSave(Enlight_Event_EventArgs $args): ?bool
    {
        $request = ActionEvent::request($args);
        if ($request === null || $request->get('_repositoryClass') !== self::REPOSITORY || !$this->isEnabled()) {
            return null;
        }

        // Same record as in Config::saveValuesAction().
        $post = $request->getPost();
        $post = \is_array($post) ? $post : [];
        $key = isset($post[0]) ? array_key_last($post) : null;
        $data = $key !== null ? ($post[$key] ?? null) : $post;
        if (!\is_array($data) || !is_numeric($data['id'] ?? null) || (int) $data['id'] === 0) {
            return null;
        }

        $current = $this->lock('id', (int) $data['id']);
        if ($current === null) {
            return null;
        }

        $number = NumberChange::resolve($current, self::text($data['number'] ?? null), self::text($data[NumberChange::LOADED_FIELD] ?? null));
        if ($number === null) {
            $this->rollBack();
            $this->reject($args, $current);

            return true;
        }

        $data['number'] = $number;
        if ($key !== null) {
            $request->setPost((string) $key, $data);
        } else {
            $request->setPost('number', $number);
        }

        return null;
    }

    public function onConvertOrder(): void
    {
        if ($this->isEnabled()) {
            $this->lock('name', self::ORDER_RANGE);
        }
    }

    public function commit(): void
    {
        $connection = $this->locked;
        $this->locked = null;
        if ($connection !== null && $connection->isTransactionActive()) {
            $connection->commit();
        }
    }

    public function rollBack(): void
    {
        $connection = $this->locked;
        $this->locked = null;
        while ($connection !== null && $connection->isTransactionActive()) {
            $connection->rollBack();
        }
    }

    /**
     * Locks a number range until commit() or rollBack().
     *
     * @param 'id'|'name' $column
     * @param int|string  $value
     *
     * @return int|null current number, null if the range does not exist
     */
    private function lock(string $column, $value): ?int
    {
        $connection = $this->container->get('dbal_connection');
        if (!$connection instanceof Connection || $this->locked !== null) {
            return null;
        }

        $connection->beginTransaction();
        $this->locked = $connection;
        $number = $this->rows->fetchAll('SELECT number FROM s_order_number WHERE ' . $column . ' = ? FOR UPDATE', [$value])[0]['number'] ?? null;
        if (!is_numeric($number)) {
            $this->rollBack();

            return null;
        }

        return (int) $number;
    }

    private function reject(Enlight_Event_EventArgs $args, int $current): void
    {
        $controller = ActionEvent::controller($args);
        // Shopware 5.6 declares View() as nullable.
        $view = $controller !== null ? $controller->View() : null;
        if ($view !== null) {
            $view->assign(['success' => false, 'message' => $this->formatter->format(
                'number_range_changed',
                'Community Security Guard: Dieser Nummernkreis wurde inzwischen genutzt, die aktuelle Nummer ist [number]. Die Änderung wurde nicht gespeichert.'
                . ' / This number range was used in the meantime, the current number is [number]. The change was not saved.',
                ['number' => (string) $current],
            )]);
        }
    }

    /**
     * @param mixed $value
     */
    private static function text($value): ?string
    {
        return \is_scalar($value) ? trim((string) $value) : null;
    }

    private function isEnabled(): bool
    {
        return $this->config->getForDefaultShop()->numberRangeGuardEnabled;
    }
}
