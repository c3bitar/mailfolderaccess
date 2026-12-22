<?php

/** Routes both interactive deletions and the daily IMAP BEFORE search. */
trait MailFolderModeration
{
    private $checked_move;
    private $delete_selection;
    private $delete_query;

    private function expiry_due(): bool
    {
        $last = (int) ($_SESSION['mailfolderaccess_last_moderation_move'] ?? 0);
        return gmdate('Y-m-d', $last) !== gmdate('Y-m-d')
            && time() >= ($_SESSION['mailfolderaccess_retry_after'] ?? 0);
    }

    private function route_moderation_request(array $args): array
    {
        $action = $args['action'] ?? '';
        $batch = 'plugin.mailfolderaccess_batch';
        $denied = 'plugin.mailfolderaccess_denied';
        if ($action === $batch) {
            return $args;
        }
        if ($this->expiry_due() && in_array($action, ['', 'list', 'refresh', 'keep-alive'], true)) {
            $this->rc->output->set_env('mailfolderaccess_check_expiry', true);
        }

        $folder = $_POST['_mbox'] ?? '';
        $purge = in_array($action, ['purge', 'folder-purge'], true);
        $expunge = in_array($action, ['expunge', 'folder-expunge'], true);
        $flag_delete = $action === 'mark' && is_string($_POST['_flag'] ?? null)
            && in_array(strtolower($_POST['_flag']), ['delete', 'deleted'], true);
        if ($flag_delete && in_array($_POST['_folders'] ?? '', ['all', 'sub'], true)) {
            $args['action'] = $denied;
            return $args;
        }
        if ($purge || $expunge || ($flag_delete && ($_POST['_folders'] ?? '') === 'cur')) {
            if (is_string($folder) && $this->is_public_moderation_folder($folder)) {
                $this->delete_selection = [$folder => '*'];
                $this->delete_query = $expunge ? 'DELETED' : 'ALL';
                $args['action'] = $batch;
            } elseif (is_string($folder) && $this->is_hide_folder($folder, $this->delimiter())) {
                $args['action'] = $denied;
            }
            return $args;
        }
        $remove = $action === 'plugin.mailfolderaccess_remove';
        if (!$remove && !$flag_delete && !in_array($action, ['delete', 'move'], true)) {
            return $args;
        }

        $target = $_POST['_target_mbox'] ?? '';
        $trash = $this->configured_folders()[3];
        $delimiter = $this->delimiter();
        $to_hide = $action === 'move' && is_string($target) && $this->is_hide_folder($target, $delimiter);
        if ($action === 'move' && !$to_hide
            && (!is_string($target) || !$this->same_folder($target, $trash))) {
            return $args;
        }

        $selection = rcmail_action::get_uids(null, null, $mixed, rcube_utils::INPUT_POST);
        $moderated = false;
        $from_hide = false;
        foreach ($selection as $source => $ids) {
            $source = (string) $source;
            if ($this->is_hide_folder($source, $delimiter)) {
                $from_hide = true;
            } elseif ($this->is_public_moderation_folder($source)) {
                $moderated = true;
            }
        }
        if ($from_hide) {
            if (!$this->is_admin_mode() || !$to_hide || $moderated) {
                $args['action'] = $denied;
            }
            return $args;
        }
        if (!$moderated) {
            if ($remove) {
                $args['action'] = $denied;
            }
            return $args;
        }
        // A browser can request the usual parent/Hide operation only. Overrides
        // are selected exclusively from server-side results, never POST data.
        if ($to_hide && (!is_string($folder)
            || !$this->same_folder($target, $this->hide_for_parent($folder, $delimiter)))) {
            $args['action'] = $denied;
            return $args;
        }
        $this->delete_selection = $selection;
        $args['action'] = $batch;
        return $args;
    }

    private function delimiter(): string
    {
        return (string) $this->rc->get_storage()->get_hierarchy_delimiter();
    }

    private function search_uids(string $folder, string $query): array
    {
        $index = $this->rc->get_storage()->search_once($folder, $query);
        if (!$index instanceof rcube_result_index || $index->is_error()) {
            throw new RuntimeException('IMAP search failed');
        }
        return $index->get();
    }

    private function validity(string $folder): int
    {
        $data = $this->rc->get_storage()->folder_data($folder);
        if (empty($data['UIDVALIDITY'])) {
            throw new RuntimeException('Missing mailbox identity');
        }
        return (int) $data['UIDVALIDITY'];
    }

    /** Resolve select-all once, after Roundcube validates the search session. */
    private function snapshot(bool $automatic): array
    {
        $storage = $this->rc->get_storage();
        $sources = $automatic ? array_fill_keys($this->configured_folders(), '*') : $this->delete_selection;
        $query = $automatic ? 'BEFORE ' . gmdate('j-M-Y', time() - 30 * 86400) : $this->delete_query;
        $pending = [];
        foreach ($sources as $folder => $uids) {
            $folder = (string) $folder;
            if ($folder === '' || $this->is_hide_folder($folder, $this->delimiter())) {
                throw new RuntimeException('Invalid source');
            }
            $validity = $this->validity($folder);
            if ($uids === '*' && !$query && !empty($_POST['_search'])) {
                $set = $storage->get_search_set()[1] ?? null;
                if (!$set || $set->get_parameters('MAILBOX') !== $folder) {
                    throw new RuntimeException('Invalid search');
                }
                $uids = $set->get();
            }
            if ($uids === '*') {
                $uids = $this->search_uids($folder, $query ?: 'ALL');
            }
            if (!is_array($uids)) {
                throw new RuntimeException('Invalid selection');
            }
            if (!$uids) {
                continue;
            }
            $uids = array_unique(array_map('strval', $uids));
            foreach ($uids as $uid) {
                if (!preg_match('/^[1-9][0-9]*$/D', $uid)) {
                    throw new RuntimeException('Invalid UID');
                }
            }
            $pending[] = ['folder' => $folder, 'validity' => $validity,
                'uids' => array_values($uids)];
        }
        return $pending;
    }

    /** No destination is assigned to a message without a complete scan. */
    private function checked_destinations(string $folder, array $uids): array
    {
        [$unwanted, $spam, $phishing, $trash] = $this->configured_folders();
        $delimiter = $this->delimiter();
        if (!$this->is_public_moderation_folder($folder)) {
            // Ordinary mail selected along with moderated mail in a mixed search.
            return [$trash => $uids];
        }
        if ($this->same_folder($folder, $phishing)) {
            return [$this->hide_for_parent($phishing, $delimiter) => $uids];
        }
        $check = $this->rc->plugins->exec_hook('mailclassification_external_check', [
            'folder' => $folder, 'uids' => $uids,
        ]);
        $groups = [];
        foreach ($uids as $uid) {
            $verdict = $check['verdicts'][$uid] ?? null;
            if (!empty($check['abort']) || !in_array($verdict, ['phishing', 'spam', 'none'], true)) {
                continue;
            }
            $parent = $folder;
            if ($verdict === 'phishing') {
                $parent = $phishing;
            } elseif ($verdict === 'spam' && $this->same_folder($folder, $unwanted)) {
                $parent = $spam;
            }
            $groups[$this->hide_for_parent($parent, $delimiter)][] = $uid;
        }
        return $groups;
    }

    private function process_group(array &$job): void
    {
        $storage = $this->rc->get_storage();
        $part = &$job['pending'][0];
        $source = $part['folder'];
        if ($this->validity($source) !== $part['validity']) {
            throw new RuntimeException('Mailbox changed');
        }
        $scan = $this->is_public_moderation_folder($source)
            && !$this->same_folder($source, $this->configured_folders()[2]);
        $uids = array_splice($part['uids'], 0, $scan ? 4 : 200);
        $groups = $this->checked_destinations($source, $uids);
        if ($this->validity($source) !== $part['validity']) {
            throw new RuntimeException('Mailbox changed during scan');
        }
        $moved = 0;
        foreach ($groups as $destination => $ids) {
            if (!$storage->folder_exists($destination, false)) {
                $this->ensure_hide_folders();
                if (!$storage->folder_exists($destination, false)) {
                    continue;
                }
            }
            $this->checked_move = [$source, (string) $destination, implode(',', $ids)];
            try {
                if ($storage->move_message($ids, (string) $destination, $source)) {
                    $moved += count($ids);
                    $job['changed'][$source] = true;
                }
            } finally {
                $this->checked_move = null;
            }
        }
        if ($moved !== count($uids)) {
            $job['failed'] = true;
        }
        if (!$part['uids']) {
            array_shift($job['pending']);
        }
        if ($moved) {
            rcmail_action_mail_index::send_unread_count($source, true);
        }
    }

    /** Each request processes one bounded group. Continuations never accept
     * folders, destinations or verdicts from the browser. */
    public function moderation_batch()
    {
        $out = $this->rc->output;
        $storage = $this->rc->get_storage();
        $previous = $storage->get_folder();
        $now = time();
        $jobs = $_SESSION['mailfolderaccess_jobs'] ?? [];
        foreach ($jobs as $key => $old) {
            if ($old['expires'] < $now) {
                unset($jobs[$key]);
            }
        }
        $token = $_POST['_batch'] ?? '';
        $job = null;
        try {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !$out->ajax_call || !$this->rc->user) {
                throw new RuntimeException('Invalid request');
            }
            if ($this->delete_selection !== null || ($_POST['_expiry'] ?? '') === '1') {
                $automatic = $this->delete_selection === null;
                if ($automatic && !$this->expiry_due()) {
                    $out->send();
                    return;
                }
                if (count($jobs) >= 8) {
                    throw new RuntimeException('Too many pending batches');
                }
                $job = ['automatic' => $automatic, 'changed' => [], 'failed' => false,
                    'from_show' => !$automatic && ($_POST['_from'] ?? '') === 'show'];
                $job['pending'] = $this->snapshot($automatic);
                if (!$automatic && !$job['pending'] && !$this->delete_query) {
                    throw new RuntimeException('Empty selection');
                }
            } elseif (is_string($token) && isset($jobs[$token])) {
                $job = $jobs[$token];
                unset($jobs[$token]);
            } else {
                throw new RuntimeException('Unknown batch');
            }
            if ($job['pending']) {
                $this->process_group($job);
            }
        } catch (Throwable $e) {
            $job['failed'] = true;
            $job['pending'] = [];
            error_log('MailFolderAccess: moderation interrupted (' . get_class($e) . ')');
        } finally {
            $storage->set_folder($previous);
        }

        $auto = !empty($job['automatic']);
        if ($job['pending']) {
            $token = bin2hex(random_bytes(16));
            $job['expires'] = time() + 300;
            $jobs[$token] = $job;
            $out->command('plugin.mailfolderaccess_more', ['batch' => $token, 'automatic' => $auto]);
        } elseif ($auto) {
            if (!$job['failed']) {
                $_SESSION['mailfolderaccess_last_moderation_move'] = time();
            }
            if (!empty($job['changed'])) {
                $out->command('plugin.mailfolderaccess_changed', array_keys($job['changed']));
            }
        } else {
            if ($job['failed']) {
                $out->command('display_message', $this->gettext('moderation_incomplete'), 'error');
            } else {
                $out->show_message('messagedeleted', 'confirmation');
            }
            if (!empty($job['from_show'])) {
                $out->command('command', 'list');
            } else {
                $out->command('refresh_list');
            }
        }
        if ($auto) {
            $_SESSION['mailfolderaccess_retry_after'] = time() + 300;
        }
        $_SESSION['mailfolderaccess_jobs'] = $jobs;
        $out->send();
    }
}
