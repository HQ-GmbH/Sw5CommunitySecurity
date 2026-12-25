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

namespace Sw5CommunitySecurity\Components\JavaScriptEscape;

use Sw5CommunitySecurity\Components\Config\DefaultShopConfigSource;
use Sw5CommunitySecurity\Components\OutputEscape\OutputEscapeRules;
use Throwable;

/**
 * Smarty post filter for compiled template code.
 *
 * Registered on Shopware's "template" service (see
 * DependencyInjection\TemplateFilterCompilerPass); Smarty runs post filters on
 * the compiled code of every template before it is stored
 * (smarty_internal_templatecompilerbase.php, compileTemplate()). Clones of the
 * template engine (documents, newsletters, product exports) inherit it.
 *
 * It also applies the module "Text output" (OutputEscape\OutputEscapeRules).
 *
 * Compiled templates are shared by all shops, so the module switch of the
 * default shop applies. If the configuration cannot be read, the hardening
 * stays active.
 */
final class CompiledTemplateFilter
{
    /**
     * @readonly
     */
    private DefaultShopConfigSource $configSource;

    /**
     * @readonly
     */
    private JavaScriptEscapeHardening $hardening;

    public function __construct(DefaultShopConfigSource $configSource, JavaScriptEscapeHardening $hardening)
    {
        $this->configSource = $configSource;
        $this->hardening = $hardening;
    }

    /**
     * Signature of a Smarty 3.1 filter callback: ($content, $template).
     *
     * @param mixed $template Smarty_Internal_Template, unused
     */
    public function filter(string $compiledCode, $template = null): string
    {
        $compiledCode = $this->escapeOutput($compiledCode, $template);

        $registered = self::registeredEscape($template);
        if ((!JavaScriptEscapeHardening::mayNeedHardening($compiledCode) && $registered === null) || !$this->isEnabled()) {
            return $compiledCode;
        }

        return $this->hardening->harden($compiledCode, $registered);
    }

    /**
     * Callable registered as modifier "escape" for the template (Smarty passes
     * the template object to post filters), or null.
     *
     * @param mixed $template
     *
     * @return mixed
     */
    private static function registeredEscape($template)
    {
        $smarty = \is_object($template) && isset($template->smarty) && \is_object($template->smarty) ? $template->smarty : null;
        $plugins = $smarty !== null && isset($smarty->registered_plugins) && \is_array($smarty->registered_plugins) ? $smarty->registered_plugins : [];
        $modifiers = $plugins['modifier'] ?? null;
        $escape = \is_array($modifiers) ? ($modifiers['escape'] ?? null) : null;

        return \is_array($escape) ? ($escape[0] ?? null) : null;
    }

    /**
     * Module "Text output" (plugin setting "outputEscapeEnabled").
     *
     * @param mixed $template
     */
    private function escapeOutput(string $compiledCode, $template): string
    {
        $path = self::filePath($template);
        if ($path === null) {
            return $compiledCode;
        }

        $escaped = OutputEscapeRules::apply($compiledCode, $path);
        if ($escaped === $compiledCode) {
            return $compiledCode;
        }

        try {
            return $this->configSource->getForDefaultShop()->outputEscapeEnabled ? $escaped : $compiledCode;
        } catch (Throwable $exception) {
            return $escaped;
        }
    }

    /**
     * Path of the template file; null for templates from a string, such as
     * mails, whose plain text must not contain entities. Blocks of a file are
     * compiled as a string, but keep the path of the file
     * (smarty_internal_compile_block.php, compileChildBlock()).
     *
     * @param mixed $template
     */
    private static function filePath($template): ?string
    {
        $source = \is_object($template) && isset($template->source) && \is_object($template->source) ? $template->source : null;
        if ($source === null) {
            return '';
        }

        $path = isset($source->filepath) && \is_string($source->filepath) ? $source->filepath : '';
        $isString = isset($source->type) && \in_array($source->type, ['string', 'eval'], true);

        return $isString && ($path === '' || $path === ($source->uid ?? null)) ? null : $path;
    }

    private function isEnabled(): bool
    {
        try {
            return $this->configSource->getForDefaultShop()->javaScriptEscapeEnabled;
        } catch (Throwable $exception) {
            return true;
        }
    }
}
