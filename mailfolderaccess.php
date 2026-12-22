<?php

/**
 * Roundcube plugin for the Indesejados, Spam, Phishing and Lixeira folders.
 * Hide folders are shown only to allowlisted Roundcube users in admin mode.
 */
class mailfolderaccess extends rcube_plugin
{
    public $task = 'mail|settings';

    private $rc;
    private $folder_names;
    private $hide_name;
    private $recovery_move = false;

    public function init()
    {
        $this->rc = rcmail::get_instance();
        $this->add_texts('localization/', true);
        $this->include_script('mailfolderaccess.js');
        $this->include_stylesheet('mailfolderaccess.css');
        $this->add_button([
            'command' => 'plugin.mailfolderaccess_recover',
            'type' => 'link',
            'class' => 'button disabled mailfolderaccess-recover',
            'classact' => 'button mailfolderaccess-recover',
            'label' => 'mailfolderaccess.recover',
            'title' => 'mailfolderaccess.recover',
            'innerclass' => 'inner',
        ], 'toolbar');

        $this->register_action(
            'plugin.mailfolderaccess_recover',
            [$this, 'recover_messages']
        );
        $this->register_action(
            'plugin.mailfolderaccess_denied',
            [$this, 'denied_action']
        );
        $this->add_hook('ready', [$this, 'on_ready']);
        $this->add_hook('storage_folders', [$this, 'storage_folders']);
        $this->add_hook('render_mailboxlist', [$this, 'render_mailboxlist']);
        $this->add_hook('folder_delete', [$this, 'folder_delete']);
        $this->add_hook('folder_rename', [$this, 'folder_rename']);
        $this->add_hook('message_delete', [$this, 'message_delete']);
        $this->add_hook('message_move', [$this, 'message_move']);
    }

    /**
     * Process the explicit ?admin toggle and deny direct UI requests to a Hide
     * mailbox when the current Roundcube login is not an allowed administrator.
     */
    public function on_ready($args)
    {
        $was_admin = $this->is_admin_mode();
        $this->update_admin_mode_from_request();
        $is_admin = $this->is_admin_mode();

        if (isset($_GET['admin']) && $is_admin) {
            $this->ensure_hide_folders();
        }

        $folder_key = hash(
            'sha256',
            $this->current_login() . "\0"
                . implode("\0", $this->configured_folders()) . "\0"
                . $this->hide_name()
        );
        if (($_SESSION['mailfolderaccess_folders_ready'] ?? null) !== $folder_key
            && $this->ensure_hide_folders()) {
            $_SESSION['mailfolderaccess_folders_ready'] = $folder_key;
        }

        $this->set_client_environment($is_admin);

        if ($this->should_deny_copy_out_of_hide($args)
            || $this->should_deny_hide_purge($args)) {
            $args['task'] = 'mail';
            $args['action'] = 'plugin.mailfolderaccess_denied';
            return $args;
        }

        if ($was_admin !== $is_admin) {
            $this->rc->get_storage()->clear_cache('mailboxes');
        }

        if (!$is_admin) {
            $this->redirect_hidden_mailbox_request();
        }

        if ($this->rc->user) {
            $this->move_expired_moderation_messages();
        }

        return $args;
    }

    /** Add configured folders that are normally unsubscribed, and hide Hide. */
    public function storage_folders($args)
    {
        $storage = $this->rc->get_storage();
        $delimiter = (string) $storage->get_hierarchy_delimiter();
        $admin = $this->is_admin_mode();
        $folders = isset($args['folders']) && is_array($args['folders'])
            ? $args['folders']
            : [];
        $root = (string) ($args['root'] ?? '');
        $name = (string) ($args['name'] ?? '*');
        $mode = strtoupper((string) ($args['mode'] ?? 'LIST'));

        // Roundcube calls this hook before it has a folder list. Preserve the
        // subscribed list for LSUB and the full list for LIST; starting from
        // an empty array here would hide ordinary folders such as Sent.
        if (!$folders) {
            try {
                $folders = $mode === 'LSUB'
                    ? $storage->list_folders_subscribed_direct($root, $name)
                    : $storage->list_folders_direct($root, $name);
            } catch (Throwable $e) {
                $folders = [];
            }
        }

        // A direct LIST includes folders the user did not subscribe to. This
        // lets the plugin show the configured mailboxes without changing the
        // account's subscription settings.
        try {
            $direct = $storage->list_folders_direct(
                $root,
                $name
            );
        } catch (Throwable $e) {
            $direct = [];
        }

        if (is_array($direct)) {
            foreach ($direct as $folder) {
                if ($this->is_managed_folder((string) $folder, $delimiter, $admin)) {
                    $folders[] = $folder;
                }
            }
        }

        $folders = array_values(array_filter(
            $folders,
            function ($folder) use ($delimiter, $admin) {
                $folder = (string) $folder;
                return $this->is_managed_folder($folder, $delimiter, $admin)
                    || (!$this->is_hide_folder($folder, $delimiter)
                        && ($admin || !$this->is_legacy_trash_folder($folder, $delimiter)));
            }
        ));

        $seen = [];
        $args['folders'] = [];
        foreach ($folders as $folder) {
            $key = mb_strtolower((string) $folder, 'UTF-8');
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $args['folders'][] = $folder;
            }
        }

        return $args;
    }

    /** Remove Hide nodes from cached/subscribed trees and folder selectors. */
    public function render_mailboxlist($args)
    {
        if (!$this->is_admin_mode() && isset($args['list']) && is_array($args['list'])) {
            $args['list'] = $this->filter_folder_tree(
                $args['list'],
                (string) ($args['delimiter'] ?? '')
            );
        }

        return $args;
    }

    /** Keep managed folders and their Hide children from being deleted. */
    public function folder_delete($args)
    {
        $folder = (string) ($args['name'] ?? '');
        $delimiter = (string) $this->rc->get_storage()->get_hierarchy_delimiter();

        if ($this->is_protected_folder($folder, $delimiter)) {
            $args['abort'] = true;
            $args['result'] = false;
        }

        return $args;
    }

    /** Prevent renaming a managed folder or renaming another folder as one. */
    public function folder_rename($args)
    {
        $old = (string) ($args['oldname'] ?? '');
        $new = (string) ($args['newname'] ?? '');
        $delimiter = (string) $this->rc->get_storage()->get_hierarchy_delimiter();

        if ($this->is_protected_folder($old, $delimiter)
            || $this->is_protected_folder($new, $delimiter)) {
            $args['abort'] = true;
            $args['result'] = false;
        }

        return $args;
    }

    /**
     * Quarantine deletes from the four moderated folders and protect Hide
     * mailboxes against ordinary deletion or moves back into visible folders.
     */
    public function message_delete($args)
    {
        $folder = (string) ($args['folder'] ?? '');
        $delimiter = (string) $this->rc->get_storage()->get_hierarchy_delimiter();

        if ($this->is_hide_folder($folder, $delimiter)) {
            $args['abort'] = true;
            return $args;
        }

        $hide = $this->hide_for_parent($folder, $delimiter);
        if ($hide === null) {
            return $args;
        }

        $storage = $this->rc->get_storage();
        if (!$storage->folder_exists($hide, false)) {
            $this->ensure_hide_folders();
        }

        // If quarantine fails, still abort the original permanent deletion.
        $storage->move_message(
            $args['uids'] ?? [],
            $hide,
            $folder
        );
        $args['abort'] = true;

        return $args;
    }

    /** Server-side guard for every Roundcube move request. */
    public function message_move($args)
    {
        if ($this->recovery_move) {
            return $args;
        }

        $delimiter = (string) $this->rc->get_storage()->get_hierarchy_delimiter();
        $source = (string) ($args['source_folder'] ?? '');
        $target = (string) ($args['target_folder'] ?? '');
        $source_is_hide = $this->is_hide_folder($source, $delimiter);
        $target_is_hide = $this->is_hide_folder($target, $delimiter);

        if ($source_is_hide) {
            if (!$this->is_admin_mode() || !$target_is_hide) {
                $args['abort'] = true;
            }

            return $args;
        }

        if ($target_is_hide) {
            $expected = $this->hide_for_parent($source, $delimiter);
            if ($expected === null || !$this->same_folder($target, $expected)) {
                $args['abort'] = true;
            } elseif ($this->rc->action === 'move'
                && ($_POST['_mailfolderaccess_delete'] ?? '') === '1'
                && ($_POST['_mbox'] ?? null) === $source
                && ($_POST['_target_mbox'] ?? null) === $target) {
                // Only change the success label for this request. Roundcube
                // still decides whether the IMAP operation succeeded.
                $this->rc->load_language(null, [], [
                    'messagemoved' => $this->rc->gettext('messagedeleted'),
                ]);
            }

            return $args;
        }

        // Roundcube normally implements Delete as a move to Trash. Preserve
        // quarantine behavior for mixed-folder searches and other clients.
        $trash_mbox = (string) $this->rc->config->get('trash_mbox', '');
        $is_trash_target = $this->same_folder($target, $this->configured_folders()[3])
            || ($trash_mbox !== '' && $this->same_folder($target, $trash_mbox));
        if ($is_trash_target) {
            $hide = $this->hide_for_parent($source, $delimiter);
            $moves_to_other_trash = !$this->same_folder(
                $source,
                $this->configured_folders()[3]
            ) || !$this->same_folder($target, $this->configured_folders()[3]);
            if ($hide !== null && $moves_to_other_trash) {
                $this->rc->get_storage()->move_message(
                    $args['uids'] ?? [],
                    $hide,
                    $source
                );
                $args['abort'] = true;
            }
        }

        return $args;
    }

    /** Handle the password-confirmed recovery action from the Hide folder. */
    public function recover_messages()
    {
        $source = $_POST['_source_folder'] ?? '';
        $target = $_POST['_target_folder'] ?? '';
        $uids = $_POST['_uid'] ?? '';
        $password = $_POST['_admin_password'] ?? '';
        $delimiter = (string) $this->rc->get_storage()->get_hierarchy_delimiter();

        if (!is_string($source) || !is_string($target)
            || !is_string($uids) || !is_string($password)
            || !preg_match('/^\d+(?:,\d+)*$/', $uids)
            || !$this->is_admin_mode()
            || !$this->is_hide_folder($source, $delimiter)
            || !$this->is_valid_recovery_target($target, $delimiter)
            || !$this->verify_roundcube_password($password)) {
            $this->rc->output->command(
                'display_message',
                $this->gettext('recovery_denied'),
                'error'
            );
            $this->rc->output->send('plugin');
            return;
        }

        $this->recovery_move = true;
        try {
            $moved = $this->rc->get_storage()->move_message(
                $uids,
                $target,
                $source
            );
        } finally {
            $this->recovery_move = false;
            $password = '';
        }

        if ($moved) {
            $this->rc->output->command(
                'display_message',
                $this->gettext('recovered'),
                'confirmation'
            );
            $this->rc->output->command('list', $source);
        } else {
            $this->rc->output->command(
                'display_message',
                $this->gettext('recovery_failed'),
                'error'
            );
        }

        $this->rc->output->send('plugin');
    }

    public function denied_action()
    {
        $this->rc->output->command(
            'display_message',
            $this->gettext('hide_operation_denied'),
            'error'
        );
        $this->rc->output->send('plugin');
    }

    private function verify_roundcube_password($password)
    {
        if ($password === '' || empty($_SESSION['password'])) {
            return false;
        }

        try {
            $stored = $this->rc->decrypt((string) $_SESSION['password']);
        } catch (Throwable $e) {
            return false;
        }

        return is_string($stored) && $stored !== '' && hash_equals($stored, $password);
    }

    private function set_client_environment($admin)
    {
        $storage = $this->rc->get_storage();
        $delimiter = (string) $storage->get_hierarchy_delimiter();
        $hide_folders = [];

        foreach ($this->configured_folders() as $parent) {
            $hide_folders[$parent] = $this->child_folder(
                $parent,
                $delimiter,
                $this->hide_name()
            );
        }

        $current = $_POST['_mbox'] ?? $_GET['_mbox'] ?? $storage->get_folder();
        $current = is_string($current) ? $current : (string) $storage->get_folder();
        $is_hide = $this->is_hide_folder($current, $delimiter);
        $is_moderated = $this->is_public_moderation_folder($current);

        $this->rc->output->set_env('mailfolderaccess_hide_map', $hide_folders);
        $this->rc->output->set_env('mailfolderaccess_delimiter', $delimiter);
        $this->rc->output->set_env('mailfolderaccess_admin_mode', (bool) $admin);
        $this->rc->output->set_env('mailfolderaccess_is_hide', $is_hide);
        $this->rc->output->set_env('mailfolderaccess_moderated', $is_moderated);
        $this->rc->output->set_env(
            'mailfolderaccess_moderation_notice',
            $this->gettext('moderation_notice')
        );
        $this->rc->output->set_env(
            'mailfolderaccess_hide_notice',
            $this->gettext('hide_notice')
        );
        $this->rc->output->set_env(
            'mailfolderaccess_notice',
            $is_hide
                ? $this->gettext('hide_notice')
                : ($is_moderated ? $this->gettext('moderation_notice') : '')
        );
        $this->rc->output->set_env('mailfolderaccess_delete_notice', $this->gettext('delete_notice'));
        $this->rc->output->set_env('mailfolderaccess_mixed_delete_notice', $this->gettext('mixed_delete_notice'));
        $this->rc->output->set_env('mailfolderaccess_recover_prompt', $this->gettext('recover_prompt'));
        $this->rc->output->set_env('mailfolderaccess_recover_password_prompt', $this->gettext('recover_password_prompt'));
        $this->rc->output->set_env('mailfolderaccess_recover_confirm', $this->gettext('recover_confirm'));
        $this->rc->output->set_env('mailfolderaccess_cancel', $this->gettext('cancel'));
        $this->rc->output->set_env('mailfolderaccess_recovered', $this->gettext('recovered'));
        $this->rc->output->set_env('mailfolderaccess_hide_operation_denied', $this->gettext('hide_operation_denied'));
        $this->rc->output->set_env('mailfolderaccess_select_individually', $this->gettext('recover_select_individually'));
    }

    private function should_deny_copy_out_of_hide($args)
    {
        if (($args['action'] ?? '') !== 'copy') {
            return false;
        }

        $delimiter = (string) $this->rc->get_storage()->get_hierarchy_delimiter();
        $target = $_POST['_target_mbox'] ?? $_GET['_target_mbox'] ?? '';
        if (!is_string($target)) {
            return false;
        }

        $multifolder = false;
        try {
            $sources = rcmail::get_uids(
                null,
                null,
                $multifolder,
                rcube_utils::INPUT_POST
            );
        } catch (Throwable $e) {
            $sources = [];
        }

        if (is_array($sources) && count($sources)) {
            foreach (array_keys($sources) as $source) {
                if ($this->is_hide_folder((string) $source, $delimiter)
                    !== $this->is_hide_folder($target, $delimiter)) {
                    return true;
                }
            }

            return false;
        }

        $source = $_POST['_mbox'] ?? $_GET['_mbox'] ?? $this->rc->get_storage()->get_folder();
        return is_string($source)
            && ($this->is_hide_folder($source, $delimiter)
                !== $this->is_hide_folder($target, $delimiter));
    }

    private function should_deny_hide_purge($args)
    {
        if (!in_array(($args['action'] ?? ''), ['purge', 'expunge'], true)) {
            return false;
        }

        $delimiter = (string) $this->rc->get_storage()->get_hierarchy_delimiter();
        $folder = $_POST['_mbox'] ?? $_GET['_mbox'] ?? $this->rc->get_storage()->get_folder();
        return is_string($folder) && $this->is_hide_folder($folder, $delimiter);
    }

    /** Move messages older than 30 days from the four moderation folders to Hide. */
    private function move_expired_moderation_messages()
    {
        $storage = $this->rc->get_storage();
        if (!method_exists($storage, 'is_connected') || !$storage->is_connected()) {
            return;
        }

        $last = (int) ($_SESSION['mailfolderaccess_last_moderation_move'] ?? 0);
        if ($last && gmdate('Y-m-d', $last) === gmdate('Y-m-d')) {
            return;
        }

        $delimiter = (string) $storage->get_hierarchy_delimiter();
        $cutoff = gmdate('j-M-Y', time() - (30 * 86400));
        $complete = true;

        try {
            foreach ($this->configured_folders() as $parent) {
                $hide = $this->child_folder($parent, $delimiter, $this->hide_name());
                if (!$storage->folder_exists($parent, false)) {
                    $complete = false;
                    continue;
                }
                if (!$storage->folder_exists($hide, false)) {
                    $this->ensure_hide_folders();
                    if (!$storage->folder_exists($hide, false)) {
                        $complete = false;
                        continue;
                    }
                }

                $expired = $storage->search_once($parent, 'BEFORE ' . $cutoff);
                if ($expired === false || $expired instanceof PEAR_Error) {
                    $complete = false;
                    continue;
                }

                if (is_object($expired) && method_exists($expired, 'count')
                    && $expired->count() > 0
                    && !$storage->move_message($expired, $hide, $parent)) {
                    $complete = false;
                }
            }
        } catch (Throwable $e) {
            $complete = false;
        }

        if ($complete) {
            $_SESSION['mailfolderaccess_last_moderation_move'] = time();
        }
    }

    private function update_admin_mode_from_request()
    {
        if (!array_key_exists('admin', $_GET)) {
            return;
        }

        $login = $this->current_login();
        $value = strtolower(trim((string) $_GET['admin']));
        $turn_off = in_array($value, ['0', 'off', 'false', 'no'], true);

        if ($turn_off || !$this->is_allowed_admin($login)) {
            unset($_SESSION['mailfolderaccess_admin']);
            return;
        }

        $_SESSION['mailfolderaccess_admin'] = $login;
    }

    private function is_admin_mode()
    {
        $login = $this->current_login();
        if ($login === '' || !$this->is_allowed_admin($login)) {
            return false;
        }

        return strtolower((string) ($_SESSION['mailfolderaccess_admin'] ?? ''))
            === strtolower($login);
    }

    private function current_login()
    {
        if (!$this->rc->user) {
            return '';
        }

        return strtolower(trim((string) $this->rc->user->get_username()));
    }

    private function is_allowed_admin($login)
    {
        if ($login === '') {
            return false;
        }

        return in_array(strtolower($login), $this->admin_logins(), true);
    }

    /**
     * Read a process environment variable first, then the plugin .env file,
     * and finally the optional Roundcube config value.
     */
    private function admin_logins()
    {
        $value = getenv('MAILFOLDERACCESS_ADMIN_USERS');

        if ($value === false || trim($value) === '') {
            $value = $this->read_admin_logins_from_env_file();
        }

        if ($value === null || trim((string) $value) === '') {
            $value = $this->rc->config->get('mailfolderaccess_admin_users', []);
        }

        if (is_string($value)) {
            $value = preg_split('/[,;\s]+/', $value, -1, PREG_SPLIT_NO_EMPTY);
        }

        if (!is_array($value)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            static function ($login) {
                return strtolower(trim((string) $login));
            },
            $value
        ))));
    }

    private function read_admin_logins_from_env_file()
    {
        $path = getenv('MAILFOLDERACCESS_ENV_FILE');
        if ($path === false || trim($path) === '') {
            $path = $this->rc->config->get('mailfolderaccess_env_file');
        }
        if (!is_string($path) || trim($path) === '') {
            $path = __DIR__ . '/.env';
        }

        if (!is_readable($path) || !is_file($path)) {
            return null;
        }

        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return null;
        }

        foreach ($lines as $line) {
            if (preg_match(
                '/^\s*(?:export\s+)?MAILFOLDERACCESS_ADMIN_USERS\s*=\s*(.*?)\s*$/',
                $line,
                $matches
            ) !== 1) {
                continue;
            }

            $value = trim($matches[1]);
            if (strlen($value) >= 2) {
                $first = $value[0];
                $last = substr($value, -1);
                if (($first === '"' && $last === '"')
                    || ($first === "'" && $last === "'")) {
                    $value = substr($value, 1, -1);
                }
            }

            return $value;
        }

        return null;
    }

    private function configured_folders()
    {
        if ($this->folder_names !== null) {
            return $this->folder_names;
        }

        $trash = (string) $this->rc->config->get('trash_mbox', 'Trash');
        if ($trash === '') {
            $trash = 'Trash';
        }

        $this->folder_names = [
            (string) $this->rc->config->get(
                'mailfolderaccess_unwanted_folder',
                'Indesejados'
            ),
            (string) $this->rc->config->get(
                'mailfolderaccess_spam_folder',
                'Spam'
            ),
            (string) $this->rc->config->get(
                'mailfolderaccess_phishing_folder',
                'Phishing'
            ),
            $trash,
        ];

        return $this->folder_names;
    }

    private function hide_name()
    {
        if ($this->hide_name === null) {
            $this->hide_name = (string) $this->rc->config->get(
                'mailfolderaccess_hide_name',
                'Hide'
            );
        }

        return $this->hide_name;
    }

    private function is_managed_folder($folder, $delimiter, $admin)
    {
        foreach ($this->configured_folders() as $parent) {
            if ($this->same_folder($folder, $parent)) {
                return true;
            }
        }

        return $admin && ($this->is_hide_folder($folder, $delimiter)
            || $this->is_legacy_trash_folder($folder, $delimiter));
    }

    private function is_valid_recovery_target($folder, $delimiter)
    {
        if ($folder === '' || $this->is_hide_folder($folder, $delimiter)) {
            return false;
        }

        try {
            $folders = $this->rc->get_storage()->list_folders_direct('', '*');
        } catch (Throwable $e) {
            return false;
        }

        if (is_array($folders)) {
            foreach ($folders as $candidate) {
                if ($this->same_folder($folder, (string) $candidate)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function hide_for_parent($folder, $delimiter)
    {
        foreach ($this->configured_folders() as $parent) {
            if ($this->same_folder($folder, $parent)) {
                return $this->child_folder($parent, $delimiter, $this->hide_name());
            }
        }

        return null;
    }

    private function is_hide_folder($folder, $delimiter)
    {
        $parents = $this->configured_folders();
        $legacy_trash = $this->legacy_trash_folder();
        if ($legacy_trash !== null) {
            $parents[] = $legacy_trash;
        }

        foreach ($parents as $parent) {
            $hide = $this->child_folder($parent, $delimiter, $this->hide_name());
            if ($this->same_folder($folder, $hide)
                || $this->is_descendant_folder($folder, $hide, $delimiter)) {
                return true;
            }
        }

        return false;
    }

    /** The previous plugin version created this extra parent instead of trash_mbox. */
    private function legacy_trash_folder()
    {
        $legacy = (string) $this->rc->config->get(
            'mailfolderaccess_trash_folder',
            'Lixeira'
        );
        $trash = (string) $this->rc->config->get('trash_mbox', 'Trash');

        if ($legacy === '' || $trash === '' || $this->same_folder($legacy, $trash)) {
            return null;
        }

        return $legacy;
    }

    private function is_legacy_trash_folder($folder, $delimiter)
    {
        $legacy = $this->legacy_trash_folder();
        if ($legacy === null) {
            return false;
        }

        return $this->same_folder($folder, $legacy)
            || $this->is_descendant_folder($folder, $legacy, $delimiter);
    }

    private function is_protected_folder($folder, $delimiter)
    {
        if ($this->is_hide_folder($folder, $delimiter)) {
            return true;
        }

        foreach ($this->configured_folders() as $parent) {
            if ($this->same_folder($folder, $parent)) {
                return true;
            }
        }

        return false;
    }

    /** Whether this is one of the public moderation folders. */
    private function is_public_moderation_folder($folder)
    {
        foreach ($this->configured_folders() as $parent) {
            if ($this->same_folder($folder, $parent)) {
                return true;
            }
        }

        return false;
    }

    private function is_descendant_folder($folder, $parent, $delimiter)
    {
        if ($delimiter === '') {
            return false;
        }

        $prefix = mb_strtolower(rtrim($parent, $delimiter) . $delimiter, 'UTF-8');
        return strpos(mb_strtolower((string) $folder, 'UTF-8'), $prefix) === 0;
    }

    private function filter_folder_tree($folders, $delimiter)
    {
        foreach ($folders as $key => $folder) {
            if (!is_array($folder)) {
                continue;
            }

            $folder_id = (string) ($folder['id'] ?? '');
            if ($this->is_hide_folder($folder_id, $delimiter)
                || $this->is_legacy_trash_folder($folder_id, $delimiter)) {
                unset($folders[$key]);
                continue;
            }

            if (isset($folder['folders']) && is_array($folder['folders'])) {
                $folders[$key]['folders'] = $this->filter_folder_tree(
                    $folder['folders'],
                    $delimiter
                );
            }
        }

        return $folders;
    }

    private function same_folder($left, $right)
    {
        return mb_strtolower(trim((string) $left), 'UTF-8')
            === mb_strtolower(trim((string) $right), 'UTF-8');
    }

    private function child_folder($parent, $delimiter, $child)
    {
        $delimiter = $delimiter !== '' ? $delimiter : '.';
        return rtrim((string) $parent, $delimiter) . $delimiter . $child;
    }

    /** Create missing parent folders and their unsubscribed Hide children. */
    private function ensure_hide_folders()
    {
        $storage = $this->rc->get_storage();
        $delimiter = (string) $storage->get_hierarchy_delimiter();
        if ($delimiter === '') {
            return false;
        }

        $complete = true;
        foreach ($this->configured_folders() as $parent) {
            try {
                if (!$storage->folder_exists($parent, false)) {
                    $storage->create_folder($parent, true);
                }
                if (!$storage->folder_exists($parent, false)) {
                    $complete = false;
                    continue;
                }
                $storage->subscribe($parent);

                $hide = $this->child_folder($parent, $delimiter, $this->hide_name());
                if (!$storage->folder_exists($hide, false)) {
                    $storage->create_folder($hide, false);
                }
                if (!$storage->folder_exists($hide, false)) {
                    $complete = false;
                    continue;
                }
                $storage->unsubscribe($hide);
            } catch (Throwable $e) {
                // A missing or read-only mailbox should not break Roundcube.
                $complete = false;
            }
        }

        $storage->clear_cache('mailboxes');
        return $complete;
    }

    /** Prevent direct Roundcube mailbox URLs from opening a hidden folder. */
    private function redirect_hidden_mailbox_request()
    {
        $requested = $_POST['_mbox'] ?? $_GET['_mbox'] ?? $_REQUEST['_mbox'] ?? null;
        if (!is_string($requested) || !$this->is_hide_folder(
            $requested,
            (string) $this->rc->get_storage()->get_hierarchy_delimiter()
        )) {
            return;
        }

        $_GET['_mbox'] = 'INBOX';
        $_REQUEST['_mbox'] = 'INBOX';
        if (isset($_POST['_mbox'])) {
            $_POST['_mbox'] = 'INBOX';
        }
    }
}
