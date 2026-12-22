(function () {
    'use strict';

    if (!window.rcmail) return;

    function sameFolder(left, right) {
        return String(left || '').toLowerCase() === String(right || '').toLowerCase();
    }

    function hideMap() {
        return rcmail.env.mailfolderaccess_hide_map || {};
    }

    function isHide(folder) {
        return Object.keys(hideMap()).some(function (parent) {
            var hide = hideMap()[parent];
            var delimiter = String(rcmail.env.mailfolderaccess_delimiter || '.');
            return sameFolder(folder, hide) ||
                String(folder || '').toLowerCase().startsWith(
                    String(hide).toLowerCase() + delimiter.toLowerCase()
                );
        });
    }

    function currentFolderIsHide() {
        return isHide(rcmail.env.mailbox || '') ||
            (!rcmail.env.mailbox && !!rcmail.env.mailfolderaccess_is_hide);
    }

    function hideFor(folder) {
        var parent = Object.keys(hideMap()).find(function (name) {
            return sameFolder(name, folder);
        });
        return parent ? hideMap()[parent] : null;
    }

    function updateNotice() {
        var folder = String(rcmail.env.mailbox || '');
        var message = currentFolderIsHide()
            ? rcmail.env.mailfolderaccess_hide_notice
            : (hideFor(folder)
                ? rcmail.env.mailfolderaccess_moderation_notice
                : '');
        var layout = document.getElementById('layout-list');
        var header = layout && layout.querySelector(':scope > .header');
        var notice = document.getElementById('mailfolderaccess-notice');

        if (!message || !header) {
            if (notice) notice.remove();
            return;
        }

        if (!notice) {
            notice = document.createElement('div');
            notice.id = 'mailfolderaccess-notice';
            notice.className = 'mailfolderaccess-notice';
            header.after(notice);
        }
        notice.textContent = message;
    }

    function updateRecoveryButton() {
        var inHide = currentFolderIsHide();
        var button = document.querySelector('.mailfolderaccess-recover');
        var visible = !!(button && rcmail.env.mailfolderaccess_admin_mode &&
            inHide);

        document.body.classList.toggle('mailfolderaccess-hide-active', inHide);
        rcmail.enable_command('delete', 'purge', 'expunge', !inHide);

        if (button) {
            button.classList.toggle('mailfolderaccess-visible', visible);
            button.classList.toggle('disabled', !visible || !selectedUids().length);
        }

        rcmail.enable_command(
            'plugin.mailfolderaccess_recover',
            visible && selectedUids().length > 0 && !rcmail.select_all_mode
        );
    }

    function selectedUids() {
        if (rcmail.env.uid) return [String(rcmail.env.uid)];
        return rcmail.message_list ? rcmail.message_list.get_selection() : [];
    }

    function confirmRecoveryPassword(source, target, uids) {
        var dialog = document.createElement('dialog');
        var form = document.createElement('form');
        var label = document.createElement('label');
        var password = document.createElement('input');
        var actions = document.createElement('div');
        var cancel = document.createElement('button');
        var confirm = document.createElement('button');

        dialog.className = 'mailfolderaccess-password-dialog';
        form.className = 'mailfolderaccess-password-form';
        label.textContent = rcmail.env.mailfolderaccess_recover_password_prompt;
        password.type = 'password';
        password.name = 'mailfolderaccess-password';
        password.autocomplete = 'current-password';
        password.required = true;
        cancel.type = 'button';
        cancel.textContent = rcmail.env.mailfolderaccess_cancel;
        confirm.type = 'submit';
        confirm.textContent = rcmail.env.mailfolderaccess_recover_confirm;
        actions.className = 'mailfolderaccess-password-actions';

        label.appendChild(password);
        actions.appendChild(cancel);
        actions.appendChild(confirm);
        form.appendChild(label);
        form.appendChild(actions);
        dialog.appendChild(form);
        document.body.appendChild(dialog);

        cancel.addEventListener('click', function () {
            dialog.close();
        });
        dialog.addEventListener('close', function () {
            password.value = '';
            dialog.remove();
        }, { once: true });
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var enteredPassword = password.value;
            if (!enteredPassword) return;

            dialog.close();
            rcmail.http_post('plugin.mailfolderaccess_recover', {
                _source_folder: source,
                _target_folder: target,
                _uid: uids.join(','),
                _admin_password: enteredPassword
            }, rcmail.display_message('movingmessage', 'loading'));
            enteredPassword = '';
        });

        dialog.showModal();
        password.focus();
    }

    function targetFolder(event, source, uids) {
        rcmail.folder_selector(event, function (target) {
            if (!target || isHide(target)) return;
            confirmRecoveryPassword(source, target, uids);
        });
    }

    function installGuards() {
        if (rcmail._mailfolderaccess_guards) return;

        function runBatch(data, automatic) {
            var lock = automatic ? false : rcmail.set_busy(true, 'deletingmessage');
            rcmail.http_post('plugin.mailfolderaccess_batch', data, lock);
        }

        function checkExpiry() {
            if (rcmail.env.task === 'mail' && rcmail.env.mailfolderaccess_check_expiry &&
                !rcmail.is_framed()) {
                rcmail.env.mailfolderaccess_check_expiry = false;
                runBatch({_expiry: '1'}, true);
            }
        }
        rcmail.addEventListener('plugin.mailfolderaccess_more', function (data) {
            runBatch({_batch: data.batch}, data.automatic);
        });
        rcmail.addEventListener('plugin.mailfolderaccess_changed', function (folders) {
            if (rcmail.message_list && folders.indexOf(rcmail.env.mailbox) !== -1) {
                rcmail.refresh_list();
            }
        });
        rcmail.addEventListener('responseafter', checkExpiry);
        checkExpiry();

        var originalDelete = rcmail.delete_messages;
        if (typeof originalDelete === 'function') {
            rcmail.delete_messages = function (event, uid) {
                var source = String(this.env.mailbox || '');
                var quarantine = hideFor(source);

                if (isHide(source)) {
                    return false;
                }

                if (quarantine) {
                    if (!window.confirm(this.env.mailfolderaccess_delete_notice)) return false;

                    var data = this.selection_post_data(uid ? {_uid: [uid]} : {});
                    if (!data._uid) return false;
                    this.http_post('plugin.mailfolderaccess_remove', data, this.set_busy(true, 'deletingmessage'));
                    return true;
                }

                if (typeof this.is_multifolder_listing === 'function' &&
                    this.is_multifolder_listing() &&
                    !window.confirm(this.env.mailfolderaccess_mixed_delete_notice)) {
                    return false;
                }

                return originalDelete.apply(this, arguments);
            };
        }

        var originalMove = rcmail.move_messages;
        if (typeof originalMove === 'function') {
            rcmail.move_messages = function (target, event, uids) {
                var source = String(this.env.mailbox || '');
                var destination = target && typeof target === 'object' ? target.id : target;

                if (destination && isHide(source) && !isHide(destination)) {
                    window.alert(this.env.mailfolderaccess_hide_operation_denied);
                    return false;
                }

                return originalMove.apply(this, arguments);
            };
        }

        var originalCopy = rcmail.copy_messages;
        if (typeof originalCopy === 'function') {
            rcmail.copy_messages = function (target, event, uids) {
                var source = String(this.env.mailbox || '');
                var destination = target && typeof target === 'object' ? target.id : target;

                if (destination && isHide(source) !== isHide(destination)) {
                    window.alert(this.env.mailfolderaccess_hide_operation_denied);
                    return false;
                }

                return originalCopy.apply(this, arguments);
            };
        }

        rcmail.register_command('plugin.mailfolderaccess_recover', function (event) {
            var source = String(this.env.mailbox || '');
            var uids = selectedUids();

            if (!this.env.mailfolderaccess_admin_mode || !currentFolderIsHide() || !uids.length) {
                return false;
            }
            if (this.select_all_mode) {
                window.alert(this.env.mailfolderaccess_select_individually);
                return false;
            }

            targetFolder(event, source, uids);
            return false;
        }, !!(rcmail.env.mailfolderaccess_admin_mode &&
            rcmail.env.mailfolderaccess_is_hide && selectedUids().length));

        if (rcmail.message_list) {
            rcmail.message_list.addEventListener('select', function () {
                updateRecoveryButton();
            });
        }

        rcmail.addEventListener('listupdate', function () {
            updateNotice();
            updateRecoveryButton();
        });

        updateNotice();
        updateRecoveryButton();
        rcmail._mailfolderaccess_guards = true;
    }

    rcmail.addEventListener('init', function () {
        installGuards();
        if (!rcmail.env.mailfolderaccess_admin_mode || rcmail.is_framed()) return;

        var folders = document.getElementById('mailboxlist');
        if (folders) {
            var exit = document.createElement('a');
            exit.id = 'mailfolderaccess-exit';
            exit.href = '?admin=off';
            exit.textContent = rcmail.env.mailfolderaccess_exit_admin;
            folders.before(exit);
        }

        // Refresh the view when the server-side grant expires. A stale tab must
        // never revoke a newer authorization from another tab.
        var remaining = Number(rcmail.env.mailfolderaccess_admin_seconds);
        if (Number.isFinite(remaining) && (folders || currentFolderIsHide())) {
            window.setTimeout(function () {
                window.location.replace('?_task=mail&_mbox=INBOX');
            }, (remaining + 1) * 1000);
        }
    });
})();
