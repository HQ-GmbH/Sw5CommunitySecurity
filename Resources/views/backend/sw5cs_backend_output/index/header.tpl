{* This file is part of Sw5CommunitySecurity. (c) HQ GmbH, licensed under the GNU General Public License v3.0. *}
{block name="backend/base/header/javascript" append}
{if $user}
{* Backend views output stored data (grid cells, customers, orders, reviews,
   comments, statistics, logs, users) as text instead of HTML. Ext JS 4.1 does not encode grid cells,
   template placeholders or tooltips by itself; data from the REST API,
   imports and plugins is not filtered by Shopware's input filter. Shopware's
   code is never copied: the original methods are wrapped and run unchanged,
   they only receive encoded values or have their output encoded. Only a few
   mail-link renderers are replaced by own minimal renderers (mailLink). *}
{include file='backend/sw5cs_backend_output/index/clean_html.tpl'}
{literal}
<script type="text/javascript">
(function () {
    'use strict';

    if (!window.Ext || !Ext.ClassManager || !Ext.String || window.sw5csBackendOutput) {
        return;
    }
    window.sw5csBackendOutput = true;

    var encode = function (value) {
        return typeof value === 'string' ? Ext.String.htmlEncode(value) : value;
    };
    // Tooltips (data-qtip): the browser decodes the attribute, the tooltip
    // then inserts it as HTML, so the text is encoded twice.
    var encodeAttribute = function (value) {
        return encode(encode(value));
    };

    // Runs callback once the class exists (now, or when its app is loaded).
    var onClass = function (className, callback) {
        Ext.ClassManager.onCreated(function () {
            var cls = Ext.ClassManager.get(className);
            if (cls && cls.prototype) {
                callback(cls.prototype);
            }
        }, null, className);
    };

    // Replaces prototype[method] by factory(original); applied once.
    var wrap = function (prototype, method, factory) {
        var original = prototype[method];
        if (typeof original !== 'function' || original.sw5csWrapped) {
            return;
        }
        var wrapped = factory(original);
        wrapped.sw5csWrapped = true;
        prototype[method] = wrapped;
    };

    // Record whose get() returns encoded strings; other methods unchanged.
    // rawFields: fields returned unencoded (the original encodes them itself).
    var encodedRecord = function (record, rawFields) {
        if (!record || typeof record.get !== 'function') {
            return record;
        }
        var copy = Object.create(record);
        copy.get = function (name) {
            var value = record.get.apply(record, arguments);
            return rawFields && rawFields.indexOf(name) !== -1 ? value : encode(value);
        };
        return copy;
    };

    // Store whose first() returns an encoded record; other methods unchanged.
    var encodedStore = function (store) {
        if (!store || typeof store.first !== 'function') {
            return store;
        }
        var copy = Object.create(store);
        copy.first = function () {
            var first = store.first.apply(store, arguments);
            return first instanceof Ext.data.Model ? encodedRecord(first) : first;
        };
        return copy;
    };

    // Renderer that receives the encoded value and an encoded record.
    var encodedRenderer = function (renderer) {
        var wrapped = function (value, metaData, record) {
            var args = Array.prototype.slice.call(arguments);
            args[0] = encode(value);
            args[2] = encodedRecord(record);
            return renderer.apply(this, args);
        };
        wrapped.sw5csWrapped = true;
        return wrapped;
    };

    // Grid columns (array or Shopware column config) of the given data
    // indexes: plain columns get an encoding renderer, existing renderers
    // receive encoded values.
    var secureColumns = function (columns, dataIndexes) {
        Ext.each(Ext.isArray(columns) ? columns : [], function (column) {
            if (!column || dataIndexes.indexOf(column.dataIndex) === -1) {
                return;
            }
            if (typeof column.renderer === 'function') {
                if (!column.renderer.sw5csWrapped) {
                    column.renderer = encodedRenderer(column.renderer);
                }
            } else {
                column.renderer = encode;
            }
        });
        return columns;
    };

    var secureColumnMethod = function (className, method, dataIndexes) {
        onClass(className, function (prototype) {
            wrap(prototype, method, function (original) {
                return function () {
                    return secureColumns(original.apply(this, arguments), dataIndexes);
                };
            });
        });
    };

    var encodeResult = function (className, method) {
        onClass(className, function (prototype) {
            wrap(prototype, method, function (original) {
                return function () {
                    return encode(original.apply(this, arguments));
                };
            });
        });
    };

    var encodeRecordFor = function (className, method) {
        onClass(className, function (prototype) {
            wrap(prototype, method, function (original) {
                return encodedRenderer(original);
            });
        });
    };

    // XTemplate whose simple placeholders ({field}, {.}) are encoded; code
    // blocks ({[ ]}), formats ({x:y}) and member functions stay as they are.
    // encodeMembers: member functions whose result is encoded as well.
    var safeTemplate = function (template, encodeMembers) {
        if (!template || typeof template.html !== 'string') {
            return template;
        }
        var members = {};
        Ext.Object.each(template, function (key, value) {
            if (typeof value === 'function' && template.hasOwnProperty(key)) {
                members[key] = value;
            }
        });
        Ext.each(encodeMembers || [], function (name) {
            if (typeof members[name] === 'function') {
                var member = members[name];
                members[name] = function () {
                    return encode(member.apply(this, arguments));
                };
            }
        });
        var html = template.html.replace(/\{(\.|[A-Za-z_][\w.\-]*)\}/g, '{$1:htmlEncode}');
        return new Ext.XTemplate(html, members);
    };

    // Format for templates with values of backend users: markup is output as
    // text, entities in the value are kept. The device icons Shopware puts
    // in front of its own labels stay as they are.
    var deviceIcon = /^<div class="sprite-[a-z\-]+" style="[\w :;\-]*">&nbsp;<\/div> ?/;
    Ext.util.Format.sw5csText = function (value) {
        if (typeof value !== 'string') {
            return value;
        }
        var icon = (deviceIcon.exec(value) || [''])[0];
        return icon + value.substr(icon.length)
            .replace(/&(?!#?\w+;)/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    };
    var textHtml = function (html) {
        return html
            .replace(/\{(\.|[A-Za-z_][\w.\-]*)\}/g, '{$1:sw5csText}')
            .replace(/\{\[Ext\.util\.Format\.ellipsis\((values\.\w+), ?(\d+)\)\]\}/g, '{[Ext.util.Format.sw5csText(Ext.util.Format.ellipsis($1, $2))]}');
    };
    // encodeMembers: member functions that return text; encodeInput: member
    // functions that build markup from a list of objects.
    var textTemplate = function (template, encodeMembers, encodeInput) {
        if (!template || typeof template.html !== 'string' || template.sw5csText) {
            return template;
        }
        var members = { sw5csText: true };
        Ext.Object.each(template, function (key, value) {
            if (typeof value === 'function' && template.hasOwnProperty(key)) {
                members[key] = value;
            }
        });
        Ext.each(encodeMembers || [], function (name) {
            var member = members[name];
            if (typeof member === 'function') {
                members[name] = function () {
                    return Ext.util.Format.sw5csText(member.apply(this, arguments));
                };
            }
        });
        Ext.each(encodeInput || [], function (name) {
            var member = members[name];
            if (typeof member === 'function') {
                members[name] = function (items) {
                    var args = Array.prototype.slice.call(arguments);
                    args[0] = Ext.Array.map(items || [], function (item) {
                        var copy = {};
                        Ext.Object.each(item, function (key, value) {
                            copy[key] = Ext.util.Format.sw5csText(value);
                        });
                        return copy;
                    });
                    return member.apply(this, args);
                };
            }
        });
        return new Ext.XTemplate(textHtml(template.html), members);
    };
    var textTemplateMethod = function (className, method, encodeMembers, encodeInput) {
        onClass(className, function (prototype) {
            wrap(prototype, method, function (original) {
                return function () {
                    var template = original.apply(this, arguments);
                    return Ext.isArray(template)
                        ? template.map(function (line) {
                            return typeof line === 'string' ? textHtml(line) : line;
                        })
                        : textTemplate(template, encodeMembers, encodeInput);
                };
            });
        });
    };

    var secureTemplateMethod = function (className, method, encodeMembers) {
        onClass(className, function (prototype) {
            wrap(prototype, method, function (original) {
                return function () {
                    return safeTemplate(original.apply(this, arguments), encodeMembers);
                };
            });
        });
    };

    // Renderer of assigned customer streams (array of {id, name}): the
    // original builds links from the raw names; it receives encoded copies.
    var streamsRenderer = function (renderer) {
        var wrapped = function (streams) {
            var args = Array.prototype.slice.call(arguments);
            if (Ext.isArray(streams)) {
                args[0] = streams.map(function (item) {
                    if (!item || typeof item !== 'object') {
                        return encode(item);
                    }
                    var copy = Object.create(item);
                    copy.id = encode(item.id);
                    copy.name = encode(item.name);
                    return copy;
                });
            }
            return renderer.apply(this, args);
        };
        wrapped.sw5csWrapped = true;
        return wrapped;
    };

    // Customer cell of the customer stream preview: the original encodes the
    // e-mail address itself, so it is passed on raw; all other fields are
    // encoded. Its tooltip (data-qtip) is then encoded a second time.
    var previewCustomerRenderer = function (renderer) {
        var wrapped = function (value, metaData, record) {
            var args = Array.prototype.slice.call(arguments),
                email = record && typeof record.get === 'function' ? record.get('email') : null,
                result, once;
            args[0] = encode(value);
            args[2] = encodedRecord(record, ['email']);
            result = renderer.apply(this, args);
            if (typeof result === 'string' && typeof email === 'string' && email !== '') {
                once = Ext.String.htmlEncode(email);
                result = result.split('data-qtip="' + once + '"').join('data-qtip="' + encode(once) + '"');
            }
            return result;
        };
        wrapped.sw5csWrapped = true;
        return wrapped;
    };

    var mailLink = function (value) {
        if (typeof value !== 'string') {
            return value;
        }
        return '<a href="mailto:' + encode(value) + '" data-qtip="' + encodeAttribute(value) + '">' + encode(value) + '</a>';
    };

    // Display fields render their value as HTML; show it as text unless
    // the field explicitly allows HTML.
    onClass('Ext.form.field.Display', function (prototype) {
        wrap(prototype, 'getDisplayValue', function (original) {
            return function () {
                var value = original.apply(this, arguments);
                return this.allowHtml === true ? value : encode(value);
            };
        });
    });

    // Grid cells of columns without a renderer (all grids and trees): the
    // prepared cell text is output as text. Columns with a renderer or
    // allowHtml are left to their renderer.
    onClass('Ext.grid.header.Container', function (prototype) {
        wrap(prototype, 'prepareData', function (original) {
            return function () {
                var result = original.apply(this, arguments),
                    headers = this.gridDataColumns || this.getGridColumns();
                if (!result || !headers) {
                    return result;
                }
                Ext.each(headers, function (header) {
                    var value = result[header.id];
                    if (typeof header.renderer !== 'function' && header.allowHtml !== true
                        && typeof value === 'string' && value !== header.emptyCellText) {
                        result[header.id] = encode(value);
                    }
                });
                return result;
            };
        });
    });

    // Tree columns (all trees): Ext.tree.Column replaces the column renderer
    // by its treeRenderer (ext-all-dev.js, Ext.tree.Column.initComponent),
    // which puts the result of the column's own renderer (default: the value
    // itself) next to its icons. Shopware's prepareData has already turned
    // the value into text (Ext.String.getText, overrides/Ext.grid.header.Container.js),
    // so the value handed on to the own renderer is encoded unless the column
    // allows HTML. treeRenderer also writes the node fields iconCls, icon,
    // cls, href and hrefTarget of the node and its parents into HTML
    // attributes as they are; these come from stored data (e.g. the album
    // icon of the media manager), so they are handed on encoded. Valid class
    // names and addresses are not changed by the encoding.
    var treeAttributeFields = ['iconCls', 'icon', 'cls', 'href', 'hrefTarget'];
    var encodedTreeRecord = function (record) {
        if (!record || typeof record.get !== 'function') {
            return record;
        }
        var copy = Object.create(record);
        copy.get = function (name) {
            var value = record.get.apply(record, arguments);
            return treeAttributeFields.indexOf(name) !== -1 ? encode(value) : value;
        };
        Object.defineProperty(copy, 'parentNode', {
            get: function () {
                return encodedTreeRecord(record.parentNode);
            }
        });
        return copy;
    };
    onClass('Ext.tree.Column', function (prototype) {
        wrap(prototype, 'treeRenderer', function (original) {
            return function (value) {
                var args = Array.prototype.slice.call(arguments);
                if (this.allowHtml !== true) {
                    args[0] = encode(value);
                }
                args[2] = encodedTreeRecord(args[2]);
                return original.apply(this, args);
            };
        });
    });

    // Generic grids and info panels (Shopware.grid.Panel, Shopware.listing.InfoPanel).
    onClass('Shopware.grid.Panel', function (prototype) {
        wrap(prototype, 'createColumn', function (original) {
            return function (model, field) {
                var column = original.apply(this, arguments);
                if (column && !column.renderer && field && field.type && field.type.type === 'string') {
                    column.renderer = encode;
                }
                return column;
            };
        });
        wrap(prototype, 'associationColumnRenderer', function (original) {
            return function () {
                return encode(original.apply(this, arguments));
            };
        });
    });
    onClass('Shopware.listing.InfoPanel', function (prototype) {
        wrap(prototype, 'createTemplateForField', function (original) {
            return function (model, field) {
                var html = original.apply(this, arguments);
                return typeof html === 'string' && field && field.name
                    ? textHtml(html.split('{' + field.name + '}').join('{' + field.name + ':htmlEncode}'))
                    : html;
            };
        });
    });

    // Customers.
    secureTemplateMethod('Shopware.apps.Customer.view.detail.Window', 'createBillingTemplate');
    secureTemplateMethod('Shopware.apps.Customer.view.detail.Window', 'createShippingTemplate');
    onClass('Shopware.apps.Customer.view.detail.Window', function (prototype) {
        wrap(prototype, 'setWindowTitle', function (original) {
            // The window title is HTML: the original builds it from an
            // encoded record (only during the call).
            return function () {
                var me = this, record = me.record;
                me.record = encodedRecord(record);
                try {
                    return original.apply(me, arguments);
                } finally {
                    me.record = record;
                }
            };
        });
    });
    onClass('Shopware.apps.Customer.view.main.CustomerList', function (prototype) {
        wrap(prototype, 'mailRenderer', function () {
            return mailLink;
        });
    });
    encodeRecordFor('Shopware.apps.Customer.view.address.List', 'nameRenderer');
    encodeRecordFor('Shopware.apps.Customer.view.address.List', 'companyRenderer');
    encodeRecordFor('Shopware.apps.Customer.view.address.List', 'addressRenderer');
    onClass('Shopware.apps.Customer.view.customer_stream.Preview', function (prototype) {
        wrap(prototype, 'getColumns', function (original) {
            return function () {
                var columns = secureColumns(original.apply(this, arguments), ['customernumber', 'city']);
                Ext.each(Ext.isArray(columns) ? columns : [], function (column) {
                    if (!column || typeof column.renderer !== 'function' || column.renderer.sw5csWrapped) {
                        return;
                    }
                    if (column.dataIndex === 'streams') {
                        column.renderer = streamsRenderer(column.renderer);
                    } else if (column.dataIndex === 'lastname') {
                        column.renderer = previewCustomerRenderer(column.renderer);
                    }
                });
                return columns;
            };
        });
    });
    // List of the selection fields for free text fields (label and help text).
    onClass('Shopware.form.field.AttributeSingleSelection', function (prototype) {
        wrap(prototype, 'getComboConfig', function (original) {
            return function () {
                var config = original.apply(this, arguments);
                if (config && !config.tpl && !config.displayField && typeof this.addDynamicDisplayField === 'function') {
                    config = this.addDynamicDisplayField(config);
                    // Only the list (HTML); displayTpl fills the text input.
                    config.tpl = safeTemplate(config.tpl, ['getRecordLabel']);
                }
                return config;
            };
        });
    });
    onClass('Shopware.form.field.CustomerSingleSelection', function (prototype) {
        wrap(prototype, 'getComboConfig', function (original) {
            return function () {
                var config = original.apply(this, arguments);
                if (config) {
                    // Only the list (HTML); displayTpl fills the text input.
                    config.tpl = safeTemplate(config.tpl);
                }
                return config;
            };
        });
    });
    secureColumnMethod('Shopware.form.field.CustomerGrid', 'createColumns', ['number', 'firstname', 'lastname', 'customerGroup', 'company']);
    onClass('Shopware.form.field.CustomerGrid', function (prototype) {
        wrap(prototype, 'mailRenderer', function () {
            return mailLink;
        });
    });

    // Orders.
    secureColumnMethod('Shopware.apps.Order.view.list.List', 'getColumns', ['number', 'transactionId']);
    onClass('Shopware.apps.Order.view.list.List', function (prototype) {
        wrap(prototype, 'customerEmailColumn', function () {
            return mailLink;
        });
        wrap(prototype, 'customerColumn', function (original) {
            // The original builds the cell from the billing address and the
            // tooltip (data-qtip) from the comments, which it encodes once.
            // It receives an encoded record and billing address, and snippets
            // encoded twice, so tooltip texts end up encoded twice as well.
            return function (value, metaData, record) {
                var args = Array.prototype.slice.call(arguments), scope = this, snippets = {};
                args[0] = encode(value);
                args[2] = encodedRecord(record);
                if (args[2] !== record && typeof record.getBilling === 'function') {
                    args[2].getBilling = function () {
                        return encodedStore(record.getBilling.apply(record, arguments));
                    };
                }
                if (scope && scope.snippets) {
                    Ext.Object.each(scope.snippets, function (key, text) {
                        snippets[key] = encodeAttribute(text);
                    });
                    scope = Object.create(scope);
                    scope.snippets = snippets;
                }
                return original.apply(scope, args);
            };
        });
    });
    secureTemplateMethod('Shopware.apps.Order.view.detail.Overview', 'createAddressTemplate');
    secureTemplateMethod('Shopware.apps.Order.view.detail.Overview', 'createPaymentTemplate');
    onClass('Shopware.apps.Order.view.detail.Overview', function (prototype) {
        wrap(prototype, 'renderCustomerEmail', function () {
            return function (value) {
                return typeof value === 'string' ? '<a href="mailto:' + encode(value) + '">' + encode(value) + '</a>' : value;
            };
        });
    });
    secureColumnMethod('Shopware.apps.Order.view.detail.Position', 'getColumns', ['articleNumber', 'articleName']);
    secureColumnMethod('Shopware.apps.Order.view.list.Position', 'getColumns', ['articleNumber', 'articleName']);
    onClass('Shopware.apps.CanceledOrder.view.tabs.order.Orders', function (prototype) {
        wrap(prototype, 'transactionRenderer', function (original) {
            return function () {
                return encode(original.apply(this, arguments));
            };
        });
        wrap(prototype, 'commentRenderer', function (original) {
            return function () {
                return encode(original.apply(this, arguments));
            };
        });
        wrap(prototype, 'customerRenderer', function (original) {
            return function () {
                return encode(original.apply(this, arguments));
            };
        });
    });

    // Reviews and blog comments.
    encodeResult('Shopware.apps.Vote.view.list.Vote', 'nameRenderer');
    secureTemplateMethod('Shopware.apps.Vote.view.list.extensions.Info', 'createTemplate', ['nameRenderer']);
    secureColumnMethod('Shopware.apps.Index.view.widgets.Rating', 'createColumns', ['productTitle', 'headline']);
    onClass('Shopware.apps.Index.view.widgets.Merchant', function (prototype) {
        wrap(prototype, 'emailColumn', function () {
            // The name (value) is encoded on the server (Controllers/Backend/Widgets.php), the address is not.
            return function (value, cellEl, record) {
                var email = record ? record.get('email') : '';
                return '<a href="mailto:' + encode(email) + '">' + value + '</a>';
            };
        });
    });
    secureColumnMethod('Shopware.apps.Blog.view.blog.detail.comments.Grid', 'getColumns', ['name', 'headline']);
    secureTemplateMethod('Shopware.apps.Blog.view.blog.detail.comments.InfoPanel', 'createInfoPanelTemplate');
    onClass('Shopware.apps.Blog.controller.Comment', function (prototype) {
        wrap(prototype, 'onDeleteSingleBlogComment', function (original) {
            // The confirmation message contains the headline as HTML.
            return function (grid, rowIndex) {
                var store = this.subApplication && this.subApplication.commentStore,
                    record = store ? store.getAt(rowIndex) : null,
                    get = record ? record.get : null;
                if (record) {
                    record.get = function (name) {
                        var result = get.apply(record, arguments);
                        return name === 'headline' ? encode(result) : result;
                    };
                }
                try {
                    return original.apply(this, arguments);
                } finally {
                    if (record) {
                        record.get = get;
                    }
                }
            };
        });
    });

    // Statistics and further lists.
    secureColumnMethod('Shopware.apps.Analytics.view.table.SearchTerms', 'getColumns', ['keyword']);
    secureColumnMethod('Shopware.apps.Analytics.view.table.SearchUrls', 'getColumns', ['referrer']);
    secureColumnMethod('Shopware.apps.Analytics.view.table.Search', 'getColumns', ['searchterm', 'shop']);
    secureColumnMethod('Shopware.apps.Notification.view.notification.Customer', 'getColumns', ['mail', 'name']);
    secureColumnMethod('Shopware.apps.NewsletterManager.view.tabs.Recipients', 'getColumns', ['address.email']);
    secureColumnMethod('Shopware.apps.Voucher.view.code.List', 'getColumns', ['code', 'number', 'firstName', 'lastName']);
    Ext.each(['Shopware.apps.Customer.view.customer_stream.Listing', 'Shopware.form.field.CustomerStreamGrid'], function (className) {
        onClass(className, function (prototype) {
            wrap(prototype, 'nameRenderer', function (original) {
                // Cell with encoded values; the tooltip (data-qtip) with values
                // encoded twice, built by the same original renderer.
                return function (value, metaData, record) {
                    var args = Array.prototype.slice.call(arguments), tooltip = {}, result;
                    args[0] = encode(value);
                    args[2] = encodedRecord(record);
                    result = original.apply(this, args);
                    if (metaData && record && typeof record.get === 'function') {
                        args[0] = encodeAttribute(value);
                        args[1] = tooltip;
                        args[2] = encodedRecord(encodedRecord(record));
                        original.apply(this, args);
                        metaData.tdAttr = tooltip.tdAttr;
                    }
                    return result;
                };
            });
        });
    });

    // Backend users.
    encodeRecordFor('Shopware.apps.UserManager.view.user.List', 'nameColumn');
    onClass('Shopware.apps.UserManager.view.user.List', function (prototype) {
        wrap(prototype, 'emailColumn', function () {
            return function (value) {
                return typeof value === 'string' ? '<a href="mailto:' + encode(value) + '">' + encode(value) + '</a>' : value;
            };
        });
    });

    // Name of the logged-in user in the logout hint (HTML).
    onClass('Shopware.apps.Index.view.Footer', function (prototype) {
        wrap(prototype, 'getLogoutSnippet', function (original) {
            return function () {
                var name = window.userName;
                window.userName = encode(name);
                try {
                    return original.apply(this, arguments);
                } finally {
                    window.userName = name;
                }
            };
        });
    });

    // Buttons of the open windows: show the text of the window title (HTML).
    // The class is a singleton, so its instance is wrapped.
    Ext.ClassManager.onCreated(function () {
        var manager = Ext.ClassManager.get('Enlight.app.WindowManagement');
        if (!manager) {
            return;
        }
        wrap(manager, 'addItem', function (original) {
            // The original encodes the text itself.
            return function (text) {
                var args = Array.prototype.slice.call(arguments);
                args[0] = typeof text === 'string' ? Ext.String.getText(text) : text;
                return original.apply(this, args);
            };
        });
    }, null, 'Enlight.app.WindowManagement');
    onClass('Enlight.app.Window', function (prototype) {
        wrap(prototype, 'setTitle', function (original) {
            return function (title) {
                var button = this.footerButton ? this._toolbarBtn : null;
                if (!button || typeof title !== 'string') {
                    return original.apply(this, arguments);
                }
                this._toolbarBtn = null;
                try {
                    return original.apply(this, arguments);
                } finally {
                    this._toolbarBtn = button;
                    button.setText(encode(Ext.String.getText(title)));
                }
            };
        });
    });

    // Manufacturers, premium products, partners, shopping worlds.
    encodeRecordFor('Shopware.apps.Supplier.view.main.List', 'nameColumn');
    onClass('Shopware.apps.Supplier.view.main.List', function (prototype) {
        wrap(prototype, 'urlColumn', function (original) {
            // Only web addresses become links.
            return function (value) {
                return /^\s*(?:https?:)?\/\//i.test(value) || !/^[^\/?#]*:/.test(value)
                    ? original.call(this, encode(value))
                    : encode(value);
            };
        });
    });
    onClass('Shopware.apps.Supplier.view.main.Edit', function (prototype) {
        wrap(prototype, 'initComponent', function (original) {
            // The original first reads the name for the window title (HTML);
            // the form reads the unchanged record afterwards.
            return function () {
                var record = this.record, get = record ? record.get : null;
                if (typeof get !== 'function') {
                    return original.apply(this, arguments);
                }
                record.get = function (name) {
                    if (name === 'name') {
                        delete record.get;
                        return encode(get.apply(record, arguments));
                    }
                    return get.apply(record, arguments);
                };
                try {
                    return original.apply(this, arguments);
                } finally {
                    delete record.get;
                }
            };
        });
    });
    onClass('Shopware.apps.Supplier.view.main.Detail', function (prototype) {
        wrap(prototype, 'getTemplate', function (original) {
            // The description is HTML from the editor; all other fields are text.
            return function () {
                var template = original.apply(this, arguments);
                return Ext.isArray(template) ? template.map(function (line) {
                    return typeof line === 'string' ? line.replace(/\{(image|name|link)\}/g, '{$1:htmlEncode}') : line;
                }) : template;
            };
        });
    });
    encodeRecordFor('Shopware.apps.Premium.view.premium.List', 'renderSubShop');
    onClass('Shopware.apps.Premium.view.premium.List', function (prototype) {
        wrap(prototype, 'nameColumn', function (original) {
            // The original reads the order number from record.data.
            return function (value, metaData, record) {
                var copy = record;
                if (record && record.data) {
                    copy = Object.create(record);
                    copy.data = Ext.apply({}, { orderNumber: encode(record.data.orderNumber) }, record.data);
                }
                return original.call(this, encode(value), metaData, copy);
            };
        });
    });
    onClass('Shopware.form.field.PartnerSingleSelection', function (prototype) {
        wrap(prototype, 'getComboConfig', function (original) {
            return function () {
                var config = original.apply(this, arguments);
                if (config) {
                    config.tpl = safeTemplate(config.tpl);
                }
                return config;
            };
        });
    });
    onClass('Shopware.apps.Emotion.view.detail.elements.Html', function (prototype) {
        wrap(prototype, 'createPreview', function (original) {
            // HTML of the shopping world: shown in a frame that runs no script.
            return function () {
                var preview = original.apply(this, arguments);
                return preview
                    ? '<iframe sandbox="" tabindex="-1" style="border:0;width:100%;height:100%;pointer-events:none" srcdoc="' + encode(preview) + '"></iframe>'
                    : preview;
            };
        });
    });

    // Selected entries of fields with several values, search fields, serial
    // numbers, e-mail log, order history.
    onClass('Ext.ux.form.field.BoxSelect', function (prototype) {
        wrap(prototype, 'getMultiSelectItemMarkup', function (original) {
            // The original builds the markup from the data of the selected
            // records; during the call it receives encoded copies. The field
            // with the value stays as it is, the original compares it.
            return function () {
                var me = this, store = me.valueStore, getRange = store ? store.getRange : null;
                if (typeof getRange !== 'function') {
                    return original.apply(me, arguments);
                }
                store.getRange = function () {
                    return Ext.Array.map(getRange.apply(store, arguments), function (record) {
                        var data = {};
                        Ext.Object.each(record.data, function (key, value) {
                            data[key] = key === me.valueField && key !== me.displayField ? value : encode(value);
                        });
                        return { data: data };
                    });
                };
                try {
                    return original.apply(me, arguments);
                } finally {
                    delete store.getRange;
                }
            };
        });
    });
    onClass('Shopware.form.field.Search', function (prototype) {
        wrap(prototype, 'createSearchComboListConfig', function (original) {
            return function () {
                var config = original.apply(this, arguments);
                if (config && typeof config.getInnerTpl === 'string') {
                    config.getInnerTpl = config.getInnerTpl
                        .replace(/\{name\}/g, '{name:htmlEncode}')
                        .replace('{[Ext.util.Format.ellipsis(values.description, 150)]}', '{[Ext.String.htmlEncode(Ext.util.Format.ellipsis(values.description, 150))]}');
                }
                return config;
            };
        });
    });
    encodeRecordFor('Shopware.apps.Article.view.esd.Serials', 'assignedCustomerColumnRenderer');
    encodeRecordFor('Shopware.apps.Order.view.detail.OrderHistory', 'userColumn');
    onClass('Shopware.apps.MailLog.view.list.MailLog', function (prototype) {
        wrap(prototype, 'contactColumnRenderer', function (original) {
            return function (contacts) {
                return original.call(this, Ext.isArray(contacts) ? contacts.map(function (contact) {
                    return Ext.apply({}, { mailAddress: encode(contact.mailAddress) }, contact);
                }) : encode(contacts));
            };
        });
    });

    // Lists of all selection fields, with and without an own template.
    onClass('Ext.view.BoundList', function (prototype) {
        wrap(prototype, 'initComponent', function (original) {
            return function () {
                original.apply(this, arguments);
                if (this.allowHtml !== true) {
                    this.tpl = textTemplate(this.tpl, ['getRecordLabel']);
                }
            };
        });
    });

    // Views with values maintained in the backend: banners, media, themes,
    // templates of shopping worlds, sorting of categories, fields with
    // several entries, product search, preview for search engines.
    textTemplateMethod('Shopware.apps.Banner.view.main.Panel', 'getBannerListTemplate');
    textTemplateMethod('Shopware.apps.MediaManager.view.media.View', 'createMediaViewTemplate');
    textTemplateMethod('Shopware.apps.MediaManager.view.media.View', 'createInfoPanelTemplate');
    textTemplateMethod('Shopware.apps.MediaManager.view.replace.Row', 'createMediaViewTemplate');
    textTemplateMethod('Shopware.apps.Theme.view.list.Theme', 'createTemplate', [], ['getItem']);
    textTemplateMethod('Shopware.apps.Emotion.view.presets.List', 'createTemplate', [], ['getItem']);
    textTemplateMethod('Shopware.apps.Emotion.view.presets.Info', 'createTemplate', ['getPluginName']);
    textTemplateMethod('Shopware.apps.Category.view.sorting.Grid', 'createProductViewTemplate');
    textTemplateMethod('Shopware.form.field.GridView', 'createTemplate');
    textTemplateMethod('Shopware.form.field.ArticleSearch', 'createDropDownMenuTpl');
    textTemplateMethod('Shopware.DataView.GooglePreview', 'createPreviewTemplate');
    onClass('Shopware.apps.Emotion.view.list.Grid', function (prototype) {
        wrap(prototype, 'createGroupingFeature', function (original) {
            return function () {
                var feature = original.apply(this, arguments);
                if (feature) {
                    feature.groupHeaderTpl = textTemplate(feature.groupHeaderTpl, ['formatName']);
                }
                return feature;
            };
        });
    });

    // Plugin manager: names, vendors, versions and icons of plugins. The
    // descriptions are HTML by design and stay unchanged. The original methods
    // run with a copy of the record, only during the call.
    var pluginFields = ['label', 'version', 'availableVersion', 'code', 'iconPath', 'localIcon', 'name', 'website', 'author', 'headline', 'text'];
    var pluginText = Ext.util.Format.sw5csText;
    var pluginRecord = function (record) {
        if (!record || typeof record.get !== 'function') {
            return record;
        }
        var copy = Object.create(record);
        copy.get = function (name) {
            var value = record.get.apply(record, arguments);
            if (name === 'website' && typeof value === 'string' && value !== '' && !/^https?:\/\//i.test(value)) {
                return '';
            }
            // Reviews may contain line breaks.
            return pluginFields.indexOf(name) === -1 ? value
                : (name === 'text' && typeof value === 'string' ? pluginText(value).replace(/&lt;br ?\/?&gt;/gi, '<br>') : pluginText(value));
        };
        Ext.each(['getProducerStore', 'getCommentsStore', 'getPluginStore'], function (name) {
            var store = record[name];
            if (!store || typeof store.first !== 'function') {
                return;
            }
            copy[name] = Object.create(store);
            copy[name].first = function () {
                return pluginRecord(store.first());
            };
            copy[name].each = function (callback, scope) {
                return store.each(function (item) {
                    return callback.call(scope || item, pluginRecord(item));
                });
            };
        });
        return copy;
    };
    var pluginArguments = function (className, method) {
        onClass(className, function (prototype) {
            wrap(prototype, method, function (original) {
                return function () {
                    return original.apply(this, Ext.Array.map(Array.prototype.slice.call(arguments), function (argument) {
                        return argument instanceof Ext.data.Model ? pluginRecord(argument) : argument;
                    }));
                };
            });
        });
    };
    var pluginProperty = function (className, property, methods) {
        onClass(className, function (prototype) {
            Ext.each(methods, function (method) {
                wrap(prototype, method, function (original) {
                    return function () {
                        var me = this, record = me[property];
                        me[property] = typeof record === 'string' ? pluginText(record) : pluginRecord(record);
                        try {
                            return original.apply(me, arguments);
                        } finally {
                            me[property] = record;
                        }
                    };
                });
            });
        });
    };
    pluginArguments('Shopware.apps.PluginManager.view.list.LocalPluginListingPage', 'nameRenderer');
    pluginArguments('Shopware.apps.PluginManager.view.list.LocalPluginListingPage', 'authorRenderer');
    pluginArguments('Shopware.apps.PluginManager.view.detail.Container', 'updateDescription');
    Ext.each(['Shopware.apps.PluginManager.view.components.StorePlugin', 'Shopware.apps.PluginManager.view.components.ExpiredPlugin'], function (className) {
        pluginProperty(className, 'record', ['createName', 'createImage', 'createAuthor', 'createBadges']);
    });
    pluginProperty('Shopware.apps.PluginManager.view.loading.Mask', 'plugin', ['createIcon', 'createHeadline']);
    pluginProperty('Shopware.apps.PluginManager.view.components.DownloadWindow', 'icon', ['createIcon']);
    pluginProperty('Shopware.apps.PluginManager.view.components.DownloadWindow', 'headline', ['createHeadline']);
    Ext.each(['Header', 'Comments', 'Meta'], function (name) {
        pluginProperty('Shopware.apps.PluginManager.view.detail.' + name, 'plugin', ['initComponent']);
    });
    onClass('Shopware.apps.PluginManager.view.detail.Window', function (prototype) {
        // The window title is HTML.
        var setTitle = prototype.setTitle;
        prototype.setTitle = function (title) {
            return setTitle.call(this, pluginText(title));
        };
    });
    pluginArguments('Shopware.apps.PluginManager.controller.Plugin', 'deletePlugin');

    // Snippets: titles with names from the database. Cells and trees are
    // covered by the rules for all grids.
    onClass('Shopware.apps.Snippet.view.main.SnippetPanel', function (prototype) {
        wrap(prototype, 'initComponent', function (original) {
            return function () {
                var me = this, store = me.shoplocaleStore, copy = store && Object.create(store);
                if (!store) {
                    return original.apply(me, arguments);
                }
                copy.each = function (callback, scope) {
                    return store.each(function (record) {
                        var get = record.get;
                        record.get = function (name) {
                            var value = get.apply(record, arguments);
                            return name === 'displayName' ? encode(value) : value;
                        };
                        try {
                            return callback.call(scope || record, record);
                        } finally {
                            delete record.get;
                        }
                    });
                };
                me.shoplocaleStore = copy;
                try {
                    return original.apply(me, arguments);
                } finally {
                    me.shoplocaleStore = store;
                }
            };
        });
    });
    var snippetItems = function (className, method) {
        onClass(className, function (prototype) {
            wrap(prototype, method, function (original) {
                return function () {
                    var items = original.apply(this, arguments);
                    Ext.each(Ext.isArray(items) ? items : [], function (item) {
                        if (!item || item.xtype !== 'fieldset') {
                            return;
                        }
                        item.title = encode(item.title);
                        Ext.each(item.items || [], function (field) {
                            if (field) {
                                field.fieldLabel = encode(field.fieldLabel);
                                field.supportText = encode(field.supportText);
                            }
                        });
                    });
                    return items;
                };
            });
        });
    };
    snippetItems('Shopware.apps.Snippet.view.main.Form', 'getItems');
    snippetItems('Shopware.apps.Snippet.view.main.TranslateForm', 'getItems');

    // Labels, help and support texts of form fields may contain simple HTML
    // (own snippets do), and Ext JS outputs them as HTML. Texts of free text
    // fields, content types and plugins are stored data: only script is removed.
    var withoutScript = function (value) {
        var cleaned = typeof value === 'string' && window.sw5csCleanHtml ? window.sw5csCleanHtml(value) : null;
        return cleaned === null ? value : cleaned;
    };
    var cleanTexts = function (target, names) {
        Ext.each(names, function (name) {
            var cleaned = withoutScript(target[name]);
            if (cleaned !== target[name]) {
                target[name] = cleaned;
            }
        });
    };
    onClass('Ext.AbstractComponent', function (prototype) {
        wrap(prototype, 'initComponent', function (original) {
            return function () {
                cleanTexts(this, ['fieldLabel', 'boxLabel', 'helpTitle', 'helpText', 'supportText']);
                return original.apply(this, arguments);
            };
        });
    });
    // Tooltips; the manager is a singleton, so its instance is wrapped.
    if (Ext.tip && Ext.tip.QuickTipManager) {
        wrap(Ext.tip.QuickTipManager, 'register', function (original) {
            return function () {
                Ext.each(arguments, function (config) {
                    Ext.each(config, function (entry) {
                        if (entry && typeof entry === 'object') {
                            cleanTexts(entry, ['title', 'text']);
                        }
                    });
                });
                return original.apply(this, arguments);
            };
        });
    }

    // Passwords, API keys and export addresses: the original functions use
    // Math.random(). During their call it is replaced by the cryptographic
    // random generator of the browser.
    var secureRandom = function (className, method) {
        var crypto = window.crypto || window.msCrypto;
        if (!crypto || typeof crypto.getRandomValues !== 'function') {
            return;
        }
        onClass(className, function (prototype) {
            wrap(prototype, method, function (original) {
                return function () {
                    var random = Math.random;
                    Math.random = function () {
                        return crypto.getRandomValues(new Uint32Array(1))[0] / 4294967296;
                    };
                    try {
                        return original.apply(this, arguments);
                    } finally {
                        Math.random = random;
                    }
                };
            });
        });
    };
    secureRandom('Shopware.apps.ProductFeed.controller.Feed', 'createRandomHash');
    secureRandom('Shopware.apps.UserManager.view.user.Create', 'randomString');
    secureRandom('Shopware.apps.Customer.controller.Detail', 'onGeneratePassword');
}());
</script>
{/literal}
{/if}
{/block}
