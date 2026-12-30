{* This file is part of Sw5CommunitySecurity. (c) HQ GmbH, licensed under the GNU General Public License v3.0. *}
{block name="backend/base/header/javascript" append}
{if $user}
{* Removes script from content before it is loaded into the backend editor
   (TinyMCE, onBeforeSetContent), whatever way it was stored. The stored
   content only changes when it is saved; the storefront output is not changed. *}
{capture name="sw5csEditorNotice"}{s namespace="backend/sw5_community_security/messages" name="content_editor_cleaned"}Community Security Guard: Script was removed from this content for editing (e.g. script elements, event attributes, javascript: addresses). The stored content only changes when you save.{/s}{/capture}
<script type="text/javascript">
    window.sw5csEditorNotice = '{$smarty.capture.sw5csEditorNotice|escape:'javascript'}';
</script>
{include file='backend/sw5cs_backend_output/index/clean_html.tpl'}
{literal}
<script type="text/javascript">
(function () {
    'use strict';

    if (!window.Ext || !Ext.ClassManager || !Ext.ClassManager.get('Shopware.form.field.TinyMCE') || !window.sw5csCleanHtml || window.sw5csEditorGuard) {
        return;
    }
    window.sw5csEditorGuard = true;

    var clean = window.sw5csCleanHtml;
    window.sw5csCleanEditorContent = clean;

    // Wraps initComponent of the editor field: the original runs unchanged first.
    var field = Ext.ClassManager.get('Shopware.form.field.TinyMCE').prototype;
    var originalInitComponent = field.initComponent;

    field.initComponent = function () {
        var me = this;
        var result = originalInitComponent.apply(me, arguments);

        me.on('rendereditor', function (component, editor) {
            if (!editor || !editor.onBeforeSetContent) {
                return;
            }
            editor.onBeforeSetContent.add(function (ed, options) {
                var cleaned = clean(options.content);
                if (cleaned === null) {
                    return;
                }
                options.content = cleaned;
                if (window.Shopware && Shopware.Notification && window.sw5csEditorNotice) {
                    // createGrowlMessage() inserts the text as HTML.
                    Shopware.Notification.createGrowlMessage('', Ext.String.htmlEncode(window.sw5csEditorNotice), '');
                }
            });
        });

        return result;
    };
}());
</script>
{/literal}
{/if}
{/block}
