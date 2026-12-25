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

namespace Sw5CommunitySecurity\Components\TemplateGuard;

/**
 * Finds Smarty constructs that have no legitimate use in templates stored in
 * the database (mail, newsletter, document, export templates) but are known
 * attack vectors in the Smarty 3.1.12 bundled with Shopware 5:
 *
 * - {extends}       file attribute is passed to eval() (CVE-2024-35226)
 * - {fetch}         reads local files / remote URLs
 * - {php}, {include_php}
 * - {insert}        name/script attributes are evaluated at compile time
 * - {function name} name is inserted into generated PHP code (CVE-2021-26120)
 * - {block name}    unsafe block names (CVE-2022-29221)
 * - $smarty.template_object  sandbox escape (CVE-2021-26119), in every index form
 * - $smarty.const   any index except a plain name: Smarty 3.1.12 strips the
 *                   quotes of the index and inserts the rest into the
 *                   generated PHP code (GHSA-9cmp-frq8-fff8)
 * - {include} with caching, cache_lifetime or cache_id: renders a sub
 *                   template with output caching, whose {nocache} sections
 *                   are evaluated without escaping (GHSA-4qj8-vmh5-pr46)
 * - Class::member   static class access (CVE-2021-21408)
 * - {config name=…} and $sConfig with the name of a password or key: the value
 *                   would be sent with the mail or export; in strict mode the
 *                   name must be written out
 * - {action}        other areas than the public ones (widgets, frontend)
 * - $smarty.server and $smarty.env, except plain values of the request
 *
 * inspectSnippet() applies further rules to text snippets.
 *
 * Tags are delimited like the Smarty 3.1.12 lexer does it
 * (engine/Library/Smarty/sysplugins/smarty_internal_templatelexer.php:
 * single-quoted strings, double-quoted strings with embedded tags and
 * backtick expressions, nested tags). Smarty only treats "{" as a tag start
 * when it is directly followed by a non-whitespace character (auto_literal),
 * which is mirrored here, so CSS and JavaScript braces are not affected.
 *
 * The check is deliberately conservative: the tag rules and the
 * template_object and const rules ignore {literal} sections and comments, so a
 * disallowed construct is reported wherever it appears. The static-class
 * rule scans the template twice, once like Smarty (with {literal} sections and
 * comments) and once treating everything as code, and reports both results.
 * Attribute values are only accepted in a plain literal form; anything Smarty
 * could read as an expression is rejected.
 *
 * Free of Shopware dependencies to keep it unit-testable.
 */
final class TemplateInspector
{
    /**
     * {insert}: Smarty evaluates its name and script attributes when
     * compiling (smarty_internal_compile_insert.php); stored content has no
     * legitimate use for it.
     */
    public const RULE_INSERT = 'insert';

    /**
     * A listed tag name directly after "{". Any following character except an
     * identifier character or "(" (a PHP function call such as fetch(), not the
     * tag) keeps the match, so "{fetch|upper …}" is a tag as well.
     */
    private const TAG_PATTERN = '/\{(extends|fetch|php|include_php|include|math|function|block|insert|config|action)(?![A-Za-z0-9_(:=])/i';

    /**
     * Allowed values of {include file=…} in strict mode (after removing the
     * outer quotes). These cover every form used by Shopware's own database
     * templates and themes:
     * - a plain template path without "..", without a leading "/" and without
     *   quotes, braces or variables, optionally with a resource prefix;
     * - "string:{config name=…}" (mail header/footer, main features);
     * - "string:{$variable.path}" (payment and country descriptions).
     */
    private const INCLUDE_FILE_PATTERNS = [
        '~^(?:[a-z]+:)?(?!/)(?!.*\.\.)[A-Za-z0-9_./\-]+$~',
        '~^string:\{config\s+name\s*=\s*(["\']?)[A-Za-z0-9_]+\1\s*\}$~',
        '~^string:\{\$[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z0-9_]+)*\}$~',
    ];

    /**
     * {math equation=…} in strict mode: a literal made of numbers, names, whitespace, commas and arithmetic.
     */
    private const MATH_EQUATION_PATTERN = '~^[A-Za-z0-9_\s.,+\-*/%()]+$~';

    /**
     * $smarty.template_object, $smarty['template_object'], $smarty.{'template_object'} …
     */
    private const TEMPLATE_OBJECT_PATTERN = '/\$smarty[\s.\[\]{}\'"]*template_object/i';

    /**
     * $smarty.const in every index form. Only "$smarty.const.NAME" is
     * accepted (SMARTY_CONST_NAME_PATTERN): Smarty compiles the plain name to
     * a constant read. Any other index ends up in the generated PHP code.
     */
    private const SMARTY_CONST_PATTERN = '/\$smarty(?![A-Za-z0-9_])[\s.\[\]{}\'"]*const(?![A-Za-z0-9_])/i';
    private const SMARTY_CONST_NAME_PATTERN = '/\G\.[A-Za-z_][A-Za-z0-9_]*/';

    /**
     * $smarty.server and $smarty.env in every index form. Accepted are values
     * of the request that templates use for links and times.
     */
    private const SERVER_VALUE_PATTERN = '/\$smarty(?![A-Za-z0-9_])[\s.\[\]{}\'"]*(?:server|env)(?![A-Za-z0-9_])/i';
    private const SERVER_VALUE_NAME_PATTERN = '/\G\.(?:HTTP_HOST|SERVER_NAME|SERVER_PORT|HTTPS|REQUEST_SCHEME|REQUEST_METHOD|REQUEST_URI|QUERY_STRING|REQUEST_TIME|HTTP_USER_AGENT|HTTP_REFERER|HTTP_ACCEPT_LANGUAGE)(?![A-Za-z0-9_])/';

    /**
     * Areas {action} may call: both are open to every visitor anyway.
     */
    private const ACTION_MODULE_PATTERN = '/^(?:widgets|frontend)$/i';
    private const ACTION_CONTROLLER_PATTERN = '/^[A-Za-z0-9_]+$/';

    /**
     * Static class access in a snippet, also at the start or end of the text.
     */
    private const SNIPPET_CLASS_PATTERN = '/::(?=[$A-Za-z_\x80-\xff]|\s*$)|^\s*:(?=[$A-Za-z_\x80-\xff])/';

    /**
     * Attributes of {include} in a snippet, searched after the first quote.
     */
    private const SNIPPET_ATTRIBUTE_PATTERN = '/\s(?:file|caching|cache_lifetime|cache_id|compile_id)\s*=/i';

    /**
     * Attributes of {include} that switch on output caching for the sub
     * template (smarty_internal_compile_include.php), as attribute or flag.
     * Searched in the top-level mask, so values inside strings do not count.
     */
    private const INCLUDE_CACHING_PATTERN = '/\s(?:caching|cache_lifetime|cache_id)(?![A-Za-z0-9_\-:])/i';
    private const FUNCTION_NAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';
    private const BLOCK_NAME_PATTERN = '/^[A-Za-z0-9_.\-]+$/';

    /**
     * Words in the names of secret settings, compared in lower case without
     * separators, and names that contain such a word but are not secret.
     */
    private const SECRET_CONFIG_PATTERN = '/password|passwort|passwd|secret|token|passphrase|apikey|accesskey|privatekey|esdkey|smtppass/';
    private const HARMLESS_CONFIG_PATTERN = '/minpassword|accountpasswordcheck|defaultpasswordencoder|doublepasswordvalidation|passwordresetcaptcha/';
    private const CONFIG_NAME_PATTERN = '/^[A-Za-z0-9_.:\-]+$/';

    /**
     * Settings as a variable. A literal index ($sConfig.name, $sConfig['name'])
     * is the only accepted form in strict mode; the whole variable could be
     * copied or output.
     */
    private const CONFIG_VARIABLE_PATTERN = '/\$(s?)config(?![A-Za-z0-9_])(\s*(?:\.|\[|->)\s*[^}|\s]*)?/i';
    private const CONFIG_INDEX_PATTERN = '/^(?:\.[A-Za-z0-9_]+(?![A-Za-z0-9_${`])|\[(["\'])[A-Za-z0-9_]+\1\])/';

    /**
     * Unquoted names: Smarty reads anything beyond a plain identifier as an expression.
     */
    private const UNQUOTED_NAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    /**
     * Attribute start as in the Smarty lexer ("\s+[0-9]*[a-zA-Z_][a-zA-Z0-9_\-:]*\s*=\s*"),
     * applied after the leading whitespace.
     */
    private const ATTRIBUTE_NAME_PATTERN = '/\G([0-9]*[A-Za-z_][A-Za-z0-9_\-:]*)\s*=(?!=)\s*/';

    /**
     * Word operators of the Smarty lexer; after a value they continue the expression.
     */
    private const WORD_OPERATORS = [
        'is', 'in', 'as', 'to', 'step', 'instanceof', 'eq', 'ne', 'neq', 'ge', 'gte', 'le', 'lte',
        'gt', 'lt', 'mod', 'not', 'and', 'or', 'xor', 'odd', 'even', 'div', 'by',
    ];

    private const LITERAL_START_PATTERN = '/\G\{\s*literal\s*\}/i';
    private const LITERAL_END_PATTERN = '/\{\s*\/literal\s*\}/i';
    private const WHITESPACE = " \t\n\r\v\f";

    /**
     * Placeholder for characters inside strings and nested tags in the masks built by lexTag().
     */
    private const MASK = 'x';

    private const STATE_TAG = 1;
    private const STATE_BACKTICK = 2;
    private const STATE_STRING = 3;
    private const MAX_SNIPPET_LENGTH = 80;

    /**
     * Characters the tag checks may read per template character (nested tags
     * are read again for each listed tag inside). Templates that need more
     * are reported as too large instead of being checked for minutes.
     */
    private const LEX_BUDGET_FACTOR = 8;
    private const LEX_BUDGET_MINIMUM = 65536;

    /**
     * @return list<Finding>
     */
    public function inspect(string $template, bool $strict = true): array
    {
        $findings = [];
        $budget = self::LEX_BUDGET_FACTOR * \strlen($template) + self::LEX_BUDGET_MINIMUM;

        if (preg_match_all(self::TAG_PATTERN, $template, $matches, \PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[1] as [$tagName, $offset]) {
                $tagName = strtolower($tagName);
                if (!$strict && $tagName === 'math') {
                    continue;
                }

                $lexed = $this->lexTag($template, $offset - 1, $budget);
                // Output caching is checked in both modes, the file name only in strict mode.
                if ($tagName === 'include' && preg_match(self::INCLUDE_CACHING_PATTERN, $lexed[2]) === 1) {
                    $findings[] = new Finding(Finding::RULE_INCLUDE_CACHING, $this->shorten($lexed[0]));
                }

                if ($tagName === 'config') {
                    if (self::isSecretSetting($lexed[0]) || ($strict && !($lexed[3] && $this->hasValidName($tagName, $lexed[0], $lexed[2], self::CONFIG_NAME_PATTERN)))) {
                        $findings[] = new Finding(Finding::RULE_SECRET_CONFIG, $this->shorten($lexed[0]));
                    }
                }

                $finding = $strict || $tagName !== 'include' ? $this->checkTag($tagName, $lexed) : null;
                if ($finding !== null) {
                    $findings[] = $finding;
                }
                if ($budget <= 0) {
                    $findings[] = new Finding(Finding::RULE_TOO_LARGE, '');
                    break;
                }
            }
        }

        if (preg_match_all(self::TEMPLATE_OBJECT_PATTERN, $template, $matches) > 0) {
            foreach ($matches[0] as $match) {
                $findings[] = new Finding(Finding::RULE_TEMPLATE_OBJECT, $this->shorten($match));
            }
        }

        if (preg_match_all(self::SMARTY_CONST_PATTERN, $template, $matches, \PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[0] as [$match, $offset]) {
                if ($match === '$smarty.const'
                    && preg_match(self::SMARTY_CONST_NAME_PATTERN, $template, $name, 0, $offset + \strlen($match)) === 1) {
                    continue;
                }
                $findings[] = new Finding(Finding::RULE_SMARTY_CONST, $this->shorten(mb_strcut($template, $offset, self::MAX_SNIPPET_LENGTH)));
            }
        }

        if (preg_match_all(self::CONFIG_VARIABLE_PATTERN, $template, $matches, \PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $index = $match[2] ?? '';
                if (self::isSecretSetting($index)
                    || ($strict && $match[1] !== '' && preg_match(self::CONFIG_INDEX_PATTERN, $index) !== 1)) {
                    $findings[] = new Finding(Finding::RULE_SECRET_CONFIG, $this->shorten($match[0]));
                }
            }
        }

        if (preg_match_all(self::SERVER_VALUE_PATTERN, $template, $matches, \PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[0] as [$match, $offset]) {
                if ($match !== '$smarty.server' || preg_match(self::SERVER_VALUE_NAME_PATTERN, $template, $name, 0, $offset + \strlen($match)) !== 1) {
                    $findings[] = new Finding(Finding::RULE_SERVER_VALUE, $this->shorten($match));
                }
            }
        }

        foreach ($this->findStaticClassAccess($template) as $tag) {
            $findings[] = new Finding(Finding::RULE_STATIC_CLASS, $this->shorten($tag));
        }

        return $findings;
    }

    /**
     * Rules for text snippets, which are used at many places of templates: in
     * addition to the general rules, a text has to be complete in itself.
     * Backticks and quotes in the text are accepted.
     *
     * @return list<Finding>
     */
    public function inspectSnippet(string $text, bool $strict = true): array
    {
        $findings = $this->inspect($text, $strict);

        if (preg_match(self::SNIPPET_CLASS_PATTERN, $text) === 1) {
            $findings[] = new Finding(Finding::RULE_STATIC_CLASS, '::');
        }
        $plainText = $this->textOutsideTags($text);
        if ($plainText === null) {
            $findings[] = new Finding(Finding::RULE_OPEN_TAG, '');
        } elseif (preg_match(self::SNIPPET_ATTRIBUTE_PATTERN, (string) substr($plainText, strcspn($plainText, '"\''))) === 1) {
            $findings[] = new Finding(Finding::RULE_INCLUDE_FILE, '');
        }

        return $findings;
    }

    /**
     * The text with a space in place of every tag, or null if a tag is not
     * closed. {literal} sections and comments are read as code.
     */
    private function textOutsideTags(string $text): ?string
    {
        if (substr($text, -1) === '{') {
            return null;
        }

        $budget = \PHP_INT_MAX;
        $plainText = '';
        $copied = 0;
        $position = 0;
        while (($start = strpos($text, '{', $position)) !== false) {
            $position = $start + 1;
            if (!$this->startsTag($text, $start)) {
                continue;
            }
            if ($text[$start + 1] === '*') {
                if (strpos($text, '*}', $start + 2) === false) {
                    return null;
                }
                continue;
            }

            [$tag, , , $isClosed] = $this->lexTag($text, $start, $budget);
            if (!$isClosed) {
                return null;
            }
            $position = $start + \strlen($tag);
            $plainText .= substr($text, $copied, $start - $copied) . ' ';
            $copied = $position;
        }

        return $plainText . substr($text, $copied);
    }

    /**
     * Shopware ignores the case of setting names.
     */
    private static function isSecretSetting(string $text): bool
    {
        $name = preg_replace('/[^a-z0-9]/', '', strtolower($text)) ?? '';

        return preg_match(self::SECRET_CONFIG_PATTERN, preg_replace(self::HARMLESS_CONFIG_PATTERN, '', $name) ?? $name) === 1;
    }

    /**
     * Smarty tags containing "::" outside single-quoted strings (static class
     * access such as Class::method(), Class::$property or Class::CONSTANT,
     * CVE-2021-21408). Shopware leaves the sandbox's static_classes empty,
     * which allows every class in Smarty 3.1.12. Double-quoted strings are
     * searched as well, they may contain tags.
     *
     * @return list<string>
     */
    private function findStaticClassAccess(string $template): array
    {
        $tags = $this->scanStaticClassAccess($template, true) + $this->scanStaticClassAccess($template, false);
        ksort($tags);

        return array_values($tags);
    }

    /**
     * With $likeSmarty, comments and {literal} sections are skipped like the
     * Smarty lexer does it (TEXT and LITERAL states). A {literal} section ends
     * at the first closing tag, which is never later than in Smarty. Without
     * $likeSmarty, every "{" outside a tag starts a tag.
     *
     * @return array<int, string> offset => tag
     */
    private function scanStaticClassAccess(string $template, bool $likeSmarty): array
    {
        $tags = [];
        $length = \strlen($template);
        $position = 0;
        $literalEnds = null;
        $literalIndex = 0;
        // Tags are read one after the other here, so the work is linear.
        $budget = \PHP_INT_MAX;
        $commentsClosed = true;

        while ($position < $length && ($start = strpos($template, '{', $position)) !== false) {
            if (!$this->startsTag($template, $start)) {
                $position = $start + 1;
                continue;
            }

            if ($template[$start + 1] === '*') {
                $commentEnd = $likeSmarty && $commentsClosed ? strpos($template, '*}', $start + 2) : false;
                if ($commentEnd === false) {
                    // No closing "*}" any more: Smarty fails to compile, keep scanning.
                    $commentsClosed = false;
                    $position = $start + 1;
                } else {
                    $position = $commentEnd + 2;
                }
                continue;
            }

            if ($likeSmarty && preg_match(self::LITERAL_START_PATTERN, $template, $match, 0, $start) === 1) {
                if ($literalEnds === null) {
                    $literalEnds = preg_match_all(self::LITERAL_END_PATTERN, $template, $ends, \PREG_OFFSET_CAPTURE) > 0 ? $ends[0] : [];
                }
                $contentStart = $start + \strlen($match[0]);
                // Offsets only grow, so the search continues where the last one stopped.
                while (isset($literalEnds[$literalIndex]) && $literalEnds[$literalIndex][1] < $contentStart) {
                    ++$literalIndex;
                }
                // Without a closing tag Smarty fails to compile; keep scanning.
                $position = isset($literalEnds[$literalIndex])
                    ? $literalEnds[$literalIndex][1] + \strlen($literalEnds[$literalIndex][0])
                    : $contentStart;
                continue;
            }

            [$tag, $code] = $this->lexTag($template, $start, $budget);
            if (strpos($code, '::') !== false) {
                $tags[$start] = $tag;
            }

            $position = $start + max(1, \strlen($tag));
        }

        return $tags;
    }

    /**
     * @param array{string, string, string, bool} $lexed see lexTag()
     */
    private function checkTag(string $tagName, array $lexed): ?Finding
    {
        [$tag, , $top, $closed] = $lexed;

        switch ($tagName) {
            case 'extends':
                return new Finding(Finding::RULE_EXTENDS, $this->shorten($tag));
            case 'fetch':
                return new Finding(Finding::RULE_FETCH, $this->shorten($tag));
            case 'php':
            case 'include_php':
                return new Finding(Finding::RULE_PHP, $this->shorten($tag));
            case 'insert':
                return new Finding(self::RULE_INSERT, $this->shorten($tag));
            case 'function':
                return $closed && $this->hasValidName($tagName, $tag, $top, self::FUNCTION_NAME_PATTERN)
                    ? null
                    : new Finding(Finding::RULE_FUNCTION_NAME, $this->shorten($tag));
            case 'block':
                return $closed && $this->hasValidName($tagName, $tag, $top, self::BLOCK_NAME_PATTERN)
                    ? null
                    : new Finding(Finding::RULE_BLOCK_NAME, $this->shorten($tag));
            case 'include':
                return $closed && $this->hasValidAttribute($tagName, $tag, $top, 'file', self::INCLUDE_FILE_PATTERNS, true)
                    ? null
                    : new Finding(Finding::RULE_INCLUDE_FILE, $this->shorten($tag));
            case 'action':
                return $closed
                    && $this->hasPlainAttribute($tag, $top, 'module', self::ACTION_MODULE_PATTERN)
                    && $this->hasPlainAttribute($tag, $top, 'controller', self::ACTION_CONTROLLER_PATTERN)
                    ? null
                    : new Finding(Finding::RULE_ACTION, $this->shorten($tag));
            case 'math':
                return $closed && $this->hasValidAttribute($tagName, $tag, $top, 'equation', [self::MATH_EQUATION_PATTERN], false)
                    ? null
                    : new Finding(Finding::RULE_MATH_EQUATION, $this->shorten($tag));
            default:
                return null;
        }
    }

    /**
     * True if the tag has exactly one attribute $name (or, if $shorthand is
     * allowed, a first value without name instead) and its value is a quoted
     * literal matching one of $patterns that is not continued as an expression.
     *
     * @param list<string> $patterns
     */
    private function hasValidAttribute(string $tagName, string $tag, string $top, string $name, array $patterns, bool $shorthand): bool
    {
        $attributes = $this->attributes($tagName, $tag, $top);
        if ($attributes === null) {
            return false;
        }

        $found = $this->singleAttribute($attributes, $name, $shorthand);
        if ($found === null || !$this->endsValue($found[1])) {
            return false;
        }

        $value = $this->quotedLiteral($found[0]['raw'], $found[0]['top']);
        if ($value === null) {
            return false;
        }

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $value) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Accepts "{tag name=foo ...}", "{tag name='foo'}", "{tag name="foo"}"
     * and the shorthand "{tag foo}" / "{tag 'foo'}". Smarty uses the whole
     * expression of the last name attribute, so exactly one name is allowed
     * and it must not be continued as an expression.
     */
    private function hasValidName(string $tagName, string $tag, string $top, string $pattern): bool
    {
        return $this->matchesPlainValue($tagName, $tag, $top, 'name', $pattern, true);
    }

    /**
     * True if {action} has exactly one attribute $name, written out and matching $pattern.
     */
    private function hasPlainAttribute(string $tag, string $top, string $name, string $pattern): bool
    {
        return $this->matchesPlainValue('action', $tag, $top, $name, $pattern, false);
    }

    private function matchesPlainValue(string $tagName, string $tag, string $top, string $attribute, string $pattern, bool $shorthand): bool
    {
        $attributes = $this->attributes($tagName, $tag, $top);
        if ($attributes === null) {
            return false;
        }

        $found = $this->singleAttribute($attributes, $attribute, $shorthand);
        if ($found === null || !$this->endsValue($found[1])) {
            return false;
        }

        $raw = $found[0]['raw'];
        $name = $this->quotedLiteral($raw, $found[0]['top']);
        if ($name === null && $raw === $found[0]['top'] && preg_match(self::UNQUOTED_NAME_PATTERN, $raw) === 1) {
            $name = $raw;
        }

        return $name !== null && preg_match($pattern, $name) === 1;
    }

    /**
     * The only attribute $name (case-insensitive) or, with $shorthand, a
     * first value without name, together with the attribute after it. Null
     * if there is none or more than one.
     *
     * @param list<array{name: ?string, raw: string, top: string}> $attributes
     *
     * @return array{array{name: ?string, raw: string, top: string}, array{name: ?string, raw: string, top: string}|null}|null
     */
    private function singleAttribute(array $attributes, string $name, bool $shorthand): ?array
    {
        $found = null;
        $count = 0;
        foreach ($attributes as $index => $attribute) {
            if ($attribute['name'] === $name || ($index === 0 && $attribute['name'] === null)) {
                ++$count;
                $found = [$attribute, $attributes[$index + 1] ?? null];
            }
        }

        if ($count !== 1 || $found === null) {
            return null;
        }

        return $shorthand || $found[0]['name'] !== null ? $found : null;
    }

    /**
     * True if a value is not continued by an operator: the next attribute,
     * if any, is a named attribute or a plain flag (nocache, append …).
     *
     * @param array{name: ?string, raw: string, top: string}|null $next
     */
    private function endsValue(?array $next): bool
    {
        if ($next === null || $next['name'] !== null) {
            return true;
        }

        return preg_match(self::UNQUOTED_NAME_PATTERN, $next['raw']) === 1
            && !\in_array(strtolower($next['raw']), self::WORD_OPERATORS, true);
    }

    /**
     * Splits the attributes of a closed tag at top-level whitespace. Each
     * entry has the lower-case attribute name (null for a value without
     * name), the raw value and the value from the top-level mask. Returns
     * null if the tag name is not followed by whitespace or the end of the tag
     * (e.g. a modifier "{include|upper …}").
     *
     * @return list<array{name: ?string, raw: string, top: string}>|null
     */
    private function attributes(string $tagName, string $tag, string $top): ?array
    {
        $offset = 1 + \strlen($tagName);
        $raw = (string) substr($tag, $offset, -1);
        $body = (string) substr($top, $offset, -1);
        $length = \strlen($body);
        $attributes = [];
        $position = 0;

        while ($position < $length) {
            $space = strspn($body, self::WHITESPACE, $position);
            if ($space === 0) {
                return null;
            }
            $position += $space;
            if ($position >= $length) {
                break;
            }

            $name = null;
            if (preg_match(self::ATTRIBUTE_NAME_PATTERN, $body, $match, 0, $position) === 1) {
                $name = strtolower($match[1]);
                $position += \strlen($match[0]);
            }

            $valueLength = strcspn($body, self::WHITESPACE, $position);
            $attributes[] = [
                'name' => $name,
                'raw' => (string) substr($raw, $position, $valueLength),
                'top' => (string) substr($body, $position, $valueLength),
            ];
            $position += $valueLength;
        }

        return $attributes;
    }

    /**
     * Content of a value that consists of exactly one quoted string without
     * escapes, or null.
     */
    private function quotedLiteral(string $raw, string $top): ?string
    {
        $quote = $raw[0] ?? '';
        $length = \strlen($top);
        if (($quote !== '"' && $quote !== "'") || $length < 2 || $top[$length - 1] !== $quote
            || strspn($top, self::MASK, 1, $length - 2) !== $length - 2) {
            return null;
        }

        $content = (string) substr($raw, 1, -1);

        return strpos($content, '\\') === false ? $content : null;
    }

    /**
     * Reads the tag that starts with "{" at $start like the Smarty 3.1.12
     * lexer (states SMARTY and DOUBLEQUOTEDSTRING): single-quoted strings,
     * double-quoted strings with embedded tags ("{…}") and backtick
     * expressions ("`$…`"), nested tags; "}" and "`" end the current tag.
     * Iterative, so deeply nested input cannot exhaust the stack. Each read
     * character is taken from $budget; when it is used up, the tag counts as
     * not closed.
     *
     * Returns
     *  0: the tag text (to the end of the template if it is not closed),
     *  1: the same with the content of single-quoted strings masked (code),
     *  2: the same with everything inside strings and nested tags masked (top level),
     *  3: whether the tag is closed.
     *
     * @return array{string, string, string, bool}
     */
    private function lexTag(string $template, int $start, int &$budget): array
    {
        $length = \strlen($template);
        if ($budget < $length - $start) {
            $length = $start + max(0, $budget);
        }
        $stack = [self::STATE_TAG];
        $code = '{';
        $top = '{';
        $i = $start + 1;

        while ($i < $length) {
            $char = $template[$i];
            $depth = \count($stack);

            if (end($stack) === self::STATE_STRING) {
                if ($char === '\\') {
                    $escaped = (string) substr($template, $i, 2);
                    $code .= $escaped;
                    $top .= str_repeat(self::MASK, \strlen($escaped));
                    $i += 2;
                    continue;
                }
                if ($char === '"') {
                    array_pop($stack);
                } elseif ($this->startsTag($template, $i)) {
                    $stack[] = self::STATE_TAG;
                } elseif ($char === '`' && ($template[$i + 1] ?? '') === '$') {
                    $stack[] = self::STATE_BACKTICK;
                }
                $code .= $char;
                $top .= $char === '"' && $depth === 2 ? $char : self::MASK;
                ++$i;
                continue;
            }

            // Single-quoted string as in the lexer: '[^'\\]*(?:\\.[^'\\]*)*'
            if ($char === "'" && preg_match("/\\G'[^'\\\\]*(?:\\\\.[^'\\\\]*)*'/", $template, $match, 0, $i) === 1) {
                $masked = "'" . str_repeat(self::MASK, \strlen($match[0]) - 2) . "'";
                $code .= $masked;
                $top .= $depth === 1 ? $masked : str_repeat(self::MASK, \strlen($match[0]));
                $i += \strlen($match[0]);
                continue;
            }

            $code .= $char;
            $top .= $depth === 1 ? $char : self::MASK;

            if ($char === '"') {
                $stack[] = self::STATE_STRING;
            } elseif ($this->startsTag($template, $i)) {
                $stack[] = self::STATE_TAG;
            } elseif ($char === '}' || $char === '`') {
                array_pop($stack);
                if ($stack === []) {
                    $budget -= $i + 1 - $start;

                    return [(string) substr($template, $start, $i - $start + 1), $code, $top, true];
                }
            }
            ++$i;
        }

        $budget -= $i - $start;

        return [(string) substr($template, $start, $i - $start), $code, $top, false];
    }

    /**
     * Smarty only starts a tag at "{" directly followed by a character that
     * is neither whitespace nor NUL (auto_literal: the lexer's "\s" rules plus
     * trim() in yy_r1_16/yy_r2_10).
     */
    private function startsTag(string $template, int $offset): bool
    {
        if ($template[$offset] !== '{') {
            return false;
        }
        $next = $template[$offset + 1] ?? '';

        return $next !== '' && $next !== "\0" && !ctype_space($next);
    }

    private function shorten(string $tag): string
    {
        $tag = preg_replace('/\s+/', ' ', $tag) ?? $tag;

        return mb_strlen($tag) > self::MAX_SNIPPET_LENGTH
            ? mb_substr($tag, 0, self::MAX_SNIPPET_LENGTH - 1) . '…'
            : $tag;
    }
}
