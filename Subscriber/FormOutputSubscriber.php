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

use Enlight\Event\SubscriberInterface;
use Enlight_Controller_ActionEventArgs;
use Sw5CommunitySecurity\Components\Config\DefaultShopConfigSource;
use Sw5CommunitySecurity\Components\OutputEscape\SelectOptions;

/**
 * Module "Text output" (plugin setting "outputEscapeEnabled"): label and
 * entries of selection fields in the forms of the shop are output as text.
 */
final class FormOutputSubscriber implements SubscriberInterface
{
    /**
     * @readonly
     */
    private DefaultShopConfigSource $config;

    public function __construct(DefaultShopConfigSource $config)
    {
        $this->config = $config;
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'Enlight_Controller_Action_PostDispatch_Frontend_Forms' => 'onForm',
        ];
    }

    public function onForm(Enlight_Controller_ActionEventArgs $args): void
    {
        // Shopware 5.6 declares View() as nullable.
        $view = $args->getSubject()->View();
        $form = $view !== null ? $view->getAssign('sSupport') : null;
        if ($view === null || !\is_array($form) || !\is_array($form['sElements'] ?? null) || !\is_array($form['sFields'] ?? null)
            || !$this->config->getForDefaultShop()->outputEscapeEnabled) {
            return;
        }

        $fields = $form['sFields'];
        foreach ($form['sElements'] as $id => $element) {
            if (!\is_array($element) || ($element['typ'] ?? null) !== 'select' || !\is_string($fields[$id] ?? null)) {
                continue;
            }
            $label = $element['label'] ?? null;
            $value = $element['value'] ?? null;
            $fields[$id] = SelectOptions::encode($fields[$id], \is_string($label) ? $label : '', \is_string($value) ? $value : '');
        }

        if ($fields !== $form['sFields']) {
            $form['sFields'] = $fields;
            $view->assign('sSupport', $form);
        }
    }
}
