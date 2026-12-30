{* This file is part of Sw5CommunitySecurity. (c) HQ GmbH, licensed under the GNU General Public License v3.0. *}
{* window.sw5csCleanHtml(html): HTML without script, or null if nothing had to be removed. *}
{literal}
<script type="text/javascript">
(function () {
    'use strict';

    if (window.sw5csCleanHtml) {
        return;
    }

    var URL_ATTRIBUTES = ['href', 'src', 'action', 'formaction', 'data', 'poster', 'background', 'codebase',
        'cite', 'longdesc', 'lowsrc', 'dynsrc', 'xlink:href', 'xml:base', 'manifest', 'value'];
    // "value" only counts on <param>. Matched after the parser decoded entities
    // and control characters and whitespace were removed.
    var VALUE_URL_ELEMENT = 'param';
    var SCRIPT_URL = /^(?:javascript:|vbscript:|livescript:|data:text\/html|data:application\/xhtml|data:text\/xml)/i;

    // Same rules as the server-side content check (HtmlInspector). DOMParser
    // creates an inert document: nothing in it is loaded or executed.
    function clean(html) {
        if (typeof html !== 'string' || html.indexOf('<') === -1 || typeof window.DOMParser !== 'function') {
            return null;
        }

        var doc = new window.DOMParser().parseFromString('<!DOCTYPE html><html><head></head><body>' + html + '</body></html>', 'text/html');

        // Unchanged content keeps its exact markup.
        return cleanTree(doc.body) ? doc.body.innerHTML : null;
    }

    // Cleans an element or document fragment. querySelectorAll() does not
    // look into <template> elements, so their content is cleaned separately.
    function cleanTree(root) {
        var removed = false;

        Array.prototype.slice.call(root.querySelectorAll('script, noscript')).forEach(function (element) {
            element.parentNode.removeChild(element);
            removed = true;
        });
        Array.prototype.slice.call(root.querySelectorAll('*')).forEach(function (element) {
            var tagName = element.tagName.toLowerCase();
            Array.prototype.slice.call(element.attributes).forEach(function (attribute) {
                var name = attribute.name.toLowerCase();
                if (name.indexOf('on') === 0 || name === 'srcdoc'
                    || (URL_ATTRIBUTES.indexOf(name) !== -1 && (name !== 'value' || tagName === VALUE_URL_ELEMENT)
                        && SCRIPT_URL.test(attribute.value.replace(/[\x00-\x20\x7f]+/g, '')))) {
                    element.removeAttribute(attribute.name);
                    removed = true;
                }
            });
            if (tagName === 'template' && element.content && cleanTree(element.content)) {
                removed = true;
            }
        });

        return removed;
    }

    window.sw5csCleanHtml = clean;
}());
</script>
{/literal}
