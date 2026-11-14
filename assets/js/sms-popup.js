/**
 * Shared pop-ups: smsPopup.notify() for results and smsPopup.confirm() for actions that need a decision.
 * All text goes in through textContent, so server and user values cannot add markup.
 */
(function () {
    'use strict';

    var NOTICE = {
        success: { icon: 'ti-circle-check', title: 'Success' },
        error: { icon: 'ti-alert-triangle', title: 'Action not completed' },
        warning: { icon: 'ti-alert-triangle', title: 'Please check' },
        info: { icon: 'ti-info-circle', title: 'Notice' }
    };
    var AUTO_CLOSE_MS = 4000;

    function make(tag, className, text) {
        var node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined && text !== null) node.textContent = String(text);
        return node;
    }

    function icon(name) {
        var node = make('i', 'ti ' + name);
        node.setAttribute('aria-hidden', 'true');
        return node;
    }

    function header(tone, iconName, title, subtitle, titleId) {
        var row = make('div', 'sms-popup__header');
        var mark = make('span', 'sms-popup__mark sms-popup__mark--' + tone);
        mark.appendChild(icon(iconName));
        var text = make('div', 'sms-popup__heading');
        var heading = make('h2', 'sms-popup__title', title);
        heading.id = titleId;
        text.appendChild(heading);
        if (subtitle) text.appendChild(make('p', 'sms-popup__subtitle', subtitle));
        var close = make('button', 'sms-popup__close');
        close.type = 'button';
        close.setAttribute('data-bs-dismiss', 'modal');
        close.setAttribute('aria-label', 'Close');
        close.appendChild(icon('ti-x'));
        row.appendChild(mark);
        row.appendChild(text);
        row.appendChild(close);
        return row;
    }

    function open(role, labelledBy, build, options) {
        var shell = make('div', 'modal fade sms-popup');
        shell.tabIndex = -1;
        shell.setAttribute('role', role);
        shell.setAttribute('aria-modal', 'true');
        shell.setAttribute('aria-labelledby', labelledBy);
        var dialog = make('div', 'modal-dialog modal-dialog-centered sms-popup__dialog');
        var content = make('div', 'modal-content sms-popup__content');
        build(content);
        dialog.appendChild(content);
        shell.appendChild(dialog);
        document.body.appendChild(shell);
        var modal = new window.bootstrap.Modal(shell, options || {});
        shell.addEventListener('hidden.bs.modal', function () {
            modal.dispose();
            shell.remove();
            // Bootstrap clears this when any modal closes, even if another one is still open.
            if (document.querySelector('.modal.show')) document.body.classList.add('modal-open');
        });
        modal.show();
        return { shell: shell, modal: modal };
    }

    var nextId = 0;

    /** @param {{type?:string,title?:string,message:string,autoClose?:boolean}} opts */
    function notify(opts) {
        var type = NOTICE[opts.type] ? opts.type : 'info';
        var meta = NOTICE[type];
        var title = opts.title || meta.title;
        if (!window.bootstrap) {
            window.alert(title + '\n\n' + opts.message);
            return Promise.resolve();
        }
        var autoClose = opts.autoClose === undefined ? type === 'success' : opts.autoClose;
        var titleId = 'smsPopupTitle' + (++nextId);
        return new Promise(function (resolve) {
            var popup = open(type === 'error' ? 'alertdialog' : 'dialog', titleId, function (content) {
                content.appendChild(header(type, meta.icon, title, null, titleId));
                content.appendChild(make('p', 'sms-popup__message', opts.message));
                var footer = make('div', 'sms-popup__footer');
                var ok = make('button', 'sms-popup__button sms-popup__button--primary', 'OK');
                ok.type = 'button';
                ok.setAttribute('data-bs-dismiss', 'modal');
                footer.appendChild(ok);
                content.appendChild(footer);
            });
            var timer = null;
            if (autoClose) {
                timer = window.setTimeout(function () { popup.modal.hide(); }, AUTO_CLOSE_MS);
                // Someone reading with the pointer on the pop-up keeps it open.
                popup.shell.querySelector('.sms-popup__content').addEventListener('mouseenter', function () {
                    window.clearTimeout(timer);
                });
            }
            popup.shell.addEventListener('hidden.bs.modal', function () {
                if (timer) window.clearTimeout(timer);
                resolve();
            });
        });
    }

    function personCard(person) {
        var card = make('div', 'sms-popup__person');
        card.appendChild(make('span', 'sms-popup__avatar', String(person.name || '?').trim().charAt(0).toUpperCase()));
        var who = make('div', 'sms-popup__who');
        var line = make('div', 'sms-popup__name-line');
        line.appendChild(make('span', 'sms-popup__name', person.name));
        if (person.username) line.appendChild(make('span', 'sms-popup__username', '@' + person.username));
        who.appendChild(line);
        if (person.email) who.appendChild(make('div', 'sms-popup__email', person.email));
        card.appendChild(who);
        var tags = make('div', 'sms-popup__tags');
        (person.tags || []).forEach(function (tag) {
            var chip = make('span', 'sms-popup__tag sms-popup__tag--' + (tag.tone || 'neutral'));
            if (tag.icon) chip.appendChild(icon(tag.icon));
            chip.appendChild(document.createTextNode(tag.label));
            tags.appendChild(chip);
        });
        card.appendChild(tags);
        return card;
    }

    /**
     * Resolves with {reason} when confirmed, or null when cancelled.
     * @param {{tone?:string,icon?:string,title:string,subtitle?:string,person?:object,impactTitle?:string,impact?:string,
     *   message?:string,reasons?:Object<string,string>,reasonLabel?:string,acknowledge?:string,actionLabel:string,actionIcon?:string}} opts
     */
    function confirm(opts) {
        var tone = opts.tone || 'danger';
        if (!window.bootstrap) {
            return Promise.resolve(window.confirm(opts.title + '\n\n' + (opts.impact || opts.message || '')) ? { reason: '' } : null);
        }
        var titleId = 'smsPopupTitle' + (++nextId);
        return new Promise(function (resolve) {
            var result = null;
            var ready = false;
            var select = null;
            var check = null;
            var secret = null;
            var action = null;
            function refresh() {
                action.disabled = !!((select && !select.value) || (check && !check.checked) || (secret && !secret.value));
            }
            var popup = open('alertdialog', titleId, function (content) {
                content.appendChild(header(tone, opts.icon || 'ti-alert-triangle', opts.title, opts.subtitle, titleId));
                var body = make('div', 'sms-popup__body');
                if (opts.person) body.appendChild(personCard(opts.person));
                if (opts.message) body.appendChild(make('p', 'sms-popup__message sms-popup__message--flush', opts.message));
                if (opts.impact) {
                    var box = make('div', 'sms-popup__impact sms-popup__impact--' + tone);
                    box.appendChild(icon('ti-shield'));
                    var words = make('div');
                    if (opts.impactTitle) words.appendChild(make('strong', null, opts.impactTitle));
                    words.appendChild(make('p', null, opts.impact));
                    box.appendChild(words);
                    body.appendChild(box);
                }
                if (opts.reasons) {
                    var selectId = 'smsPopupReason' + nextId;
                    var label = make('label', 'sms-popup__label', opts.reasonLabel || 'Reason');
                    label.htmlFor = selectId;
                    select = make('select', 'form-select sms-popup__select');
                    select.id = selectId;
                    select.required = true;
                    var blank = make('option', null, 'Select a reason');
                    blank.value = '';
                    select.appendChild(blank);
                    Object.keys(opts.reasons).forEach(function (code) {
                        var option = make('option', null, opts.reasons[code]);
                        option.value = code;
                        select.appendChild(option);
                    });
                    select.addEventListener('change', refresh);
                    body.appendChild(label);
                    body.appendChild(select);
                }
                if (opts.password) {
                    var secretId = 'smsPopupPassword' + nextId;
                    var secretLabel = make('label', 'sms-popup__label', opts.passwordLabel || 'Password');
                    secretLabel.htmlFor = secretId;
                    secret = make('input', 'form-control sms-popup__select');
                    secret.id = secretId;
                    secret.type = 'password';
                    secret.autocomplete = 'current-password';
                    secret.addEventListener('input', refresh);
                    secret.addEventListener('keydown', function (event) {
                        if (event.key === 'Enter' && !action.disabled) action.click();
                    });
                    body.appendChild(secretLabel);
                    body.appendChild(secret);
                }
                if (opts.acknowledge) {
                    var row = make('label', 'sms-popup__ack');
                    check = make('input', 'form-check-input');
                    check.type = 'checkbox';
                    check.addEventListener('change', refresh);
                    row.appendChild(check);
                    row.appendChild(make('span', null, opts.acknowledge));
                    body.appendChild(row);
                }
                content.appendChild(body);
                var footer = make('div', 'sms-popup__footer');
                var cancel = make('button', 'sms-popup__button sms-popup__button--ghost', 'Cancel');
                cancel.type = 'button';
                cancel.setAttribute('data-bs-dismiss', 'modal');
                action = make('button', 'sms-popup__button sms-popup__button--' + tone);
                action.type = 'button';
                if (opts.actionIcon) action.appendChild(icon(opts.actionIcon));
                action.appendChild(document.createTextNode(opts.actionLabel));
                footer.appendChild(cancel);
                footer.appendChild(action);
                content.appendChild(footer);
                refresh();
            }, { backdrop: 'static' });
            action.addEventListener('click', function () {
                result = { reason: select ? select.value : '', password: secret ? secret.value : '' };
                // Bootstrap ignores hide() while the opening animation runs.
                if (ready) popup.modal.hide();
            });
            popup.shell.addEventListener('shown.bs.modal', function () {
                ready = true;
                if (result) popup.modal.hide();
                else if (secret) secret.focus();
            });
            popup.shell.addEventListener('hidden.bs.modal', function () { resolve(result); });
        });
    }

    /**
     * Read-only record pop-up. Empty values are left out.
     * @param {{title:string,subtitle?:string,icon?:string,closeLabel?:string,
     *   hero?:{label:string,value:string,status?:string,tone?:string},
     *   fields?:Array<{label:string,lines:Array<string>}>,
     *   sections?:Array<{title:string,rows:Array<Array<string>>}>,
     *   links?:Array<{label:string,href:string,icon?:string}>}} opts
     */
    function details(opts) {
        if (!window.bootstrap) return Promise.resolve();
        var titleId = 'smsPopupTitle' + (++nextId);
        return new Promise(function (resolve) {
            var popup = open('dialog', titleId, function (content) {
                content.appendChild(header('info', opts.icon || 'ti-receipt', opts.title, opts.subtitle, titleId));
                var body = make('div', 'sms-popup__body sms-popup__body--scroll');
                if (opts.hero) {
                    var hero = make('div', 'sms-popup__hero');
                    var figure = make('div');
                    figure.appendChild(make('span', 'sms-popup__hero-label', opts.hero.label));
                    figure.appendChild(make('strong', 'sms-popup__hero-value', opts.hero.value));
                    hero.appendChild(figure);
                    if (opts.hero.status) hero.appendChild(make('span', 'sms-popup__hero-status sms-popup__hero-status--' + (opts.hero.tone || 'neutral'), opts.hero.status));
                    body.appendChild(hero);
                }
                if (opts.fields && opts.fields.length) {
                    var grid = make('div', 'sms-popup__fields');
                    opts.fields.forEach(function (field) {
                        var lines = (field.lines || []).filter(Boolean);
                        if (!lines.length) return;
                        var cell = make('div');
                        cell.appendChild(make('span', 'sms-popup__field-label', field.label));
                        lines.forEach(function (line) { cell.appendChild(make('p', 'sms-popup__field-line', line)); });
                        grid.appendChild(cell);
                    });
                    body.appendChild(grid);
                }
                (opts.sections || []).forEach(function (section) {
                    var rows = (section.rows || []).filter(function (row) { return row[1] !== null && row[1] !== undefined && row[1] !== ''; });
                    if (!rows.length) return;
                    body.appendChild(make('h3', 'sms-popup__section', section.title));
                    var list = make('dl', 'sms-popup__rows');
                    rows.forEach(function (row) {
                        list.appendChild(make('dt', null, row[0]));
                        list.appendChild(make('dd', null, row[1]));
                    });
                    body.appendChild(list);
                });
                content.appendChild(body);
                var footer = make('div', 'sms-popup__footer');
                (opts.links || []).forEach(function (item) {
                    var link = make('a', 'sms-popup__button sms-popup__button--ghost');
                    link.href = item.href;
                    if (item.icon) link.appendChild(icon(item.icon));
                    link.appendChild(document.createTextNode(item.label));
                    footer.appendChild(link);
                });
                var close = make('button', 'sms-popup__button sms-popup__button--primary', opts.closeLabel || 'Close');
                close.type = 'button';
                close.setAttribute('data-bs-dismiss', 'modal');
                footer.appendChild(close);
                content.appendChild(footer);
            });
            popup.shell.querySelector('.sms-popup__dialog').classList.add('sms-popup__dialog--wide');
            popup.shell.addEventListener('hidden.bs.modal', function () { resolve(); });
        });
    }

    window.smsPopup = { notify: notify, confirm: confirm, details: details };

    // A server message stays readable as a normal alert if this script never runs.
    document.addEventListener('DOMContentLoaded', function () {
        if (!window.bootstrap) return;
        var first = document.querySelector('[data-sms-popup]');
        if (!first) return;
        first.classList.add('d-none');
        notify({
            type: first.getAttribute('data-sms-popup'),
            title: first.getAttribute('data-sms-popup-title') || undefined,
            message: first.getAttribute('data-sms-popup-message') || first.textContent.trim()
        });
    });
})();
