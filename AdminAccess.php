<?php

/** Authorize a short review of the current mailbox without replacing its IMAP login. */
trait MailFolderAdminAccess
{
    /** Roundcube drops empty query values when rebuilding the URL after login. */
    public function admin_login_hint($form)
    {
        $requested = $_GET['admin'] ?? $_GET['_admin'] ?? null;
        if (!in_array($requested, ['', '1'], true) && ($_POST['_url'] ?? '') !== '_admin=1') {
            return $form;
        }

        $this->add_texts('localization/');
        $form['hidden']['url'] = '<input type="hidden" name="_url" id="rcmloginurl" value="_admin=1">';
        $form['inputs'] = ['mailfolderaccess' => [
            'content' => html::quote($this->gettext('login_first')),
        ]] + $form['inputs'];

        return $form;
    }

    private function is_admin_mode(): bool
    {
        $grant = $_SESSION['mailfolderaccess_admin'] ?? null;
        return is_array($grant)
            && ($grant['expires'] ?? 0) > time()
            && ($grant['mailbox'] ?? '') === $this->current_login()
            && !empty($this->rc->user->ID)
            && ($grant['user_id'] ?? null) === (int) $this->rc->user->ID
            && $this->is_allowed_admin($grant['login'] ?? '');
    }

    private function revoke_admin_access(): void
    {
        if (!isset($_SESSION['mailfolderaccess_admin'])) {
            return;
        }

        $this->rc->session->remove('mailfolderaccess_admin');
        // Search results and the last selected folder can refer to a Hide.
        foreach (['search', 'search_request', 'last_text_search'] as $key) {
            $this->rc->session->remove($key);
        }
        $_SESSION['mbox'] = 'INBOX';
        $this->rc->get_storage()->clear_cache('mailboxes', true);
    }

    private function handle_admin_access(array $args): void
    {
        if (!$this->is_admin_mode()) {
            $this->revoke_admin_access();
        }

        $value = $_GET['admin'] ?? $_GET['_admin'] ?? null;
        if (!is_string($value) || $args['task'] !== 'mail' || !empty($args['action'])
            || $this->rc->output->ajax_call || $this->rc->output->get_env('framed')) {
            return;
        }

        $this->revoke_admin_access();
        if (in_array(strtolower(trim($value)), ['off', '0', 'false', 'no'], true)) {
            $this->rc->output->redirect(['_task' => 'mail', '_mbox' => 'INBOX'], 0);
            return;
        }

        $failed = $_SERVER['REQUEST_METHOD'] === 'POST';
        if ($failed) {
            $login = $_POST['_admin_user'] ?? null;
            $password = $_POST['_admin_password'] ?? null;
            $login = is_string($login) ? strtolower(trim($login)) : '';
            if (is_string($password) && $this->current_login() !== '' && !empty($this->rc->user->ID)
                && $this->rc->check_request() && $this->verify_admin_credentials($login, $password)) {
                // Renew the session identifier, retaining the mailbox, its credentials and preferences.
                $this->rc->session->regenerate_id();
                $this->rc->session->set_auth_cookie();
                $_SESSION['mailfolderaccess_admin'] = [
                    'login' => $login,
                    'mailbox' => $this->current_login(),
                    'user_id' => (int) $this->rc->user->ID,
                    'expires' => time() + 900,
                ];
                $this->rc->session->remove('mailfolderaccess_folders_ready');
                $this->rc->output->redirect(['_task' => 'mail', '_mbox' => 'INBOX'], 0);
                return;
            }
        }

        $this->show_admin_form($failed);
    }

    /** Use an independent TLS connection. Never call rcmail::login() or change storage credentials. */
    private function verify_admin_credentials(string $login, string $password): bool
    {
        if ($password === '' || strlen($password) > 1024 || !$this->is_allowed_admin($login)) {
            return false;
        }

        $server = $this->rc->config->get('imap_host');
        if (!is_string($server) || !extension_loaded('openssl')) {
            return false;
        }
        [$host, $scheme, $port] = rcube_utils::parse_host_uri($server, 143, 993);
        if (!$host || !in_array($scheme, ['ssl', 'imaps', 'tls'], true)) {
            return false;
        }

        $imap = new rcube_imap_generic();
        try {
            // Apply the Roundcube account lock and also limit the requesting mailbox
            // when the administrator has never signed in to this Roundcube instance.
            $user = rcube_user::query($login, $host);
            $cache = $this->rc->get_cache('mailfolderaccess', 'db', 60);
            // The DB cache can retain expired records until garbage collection.
            $recent = $cache->get('failures');
            $attempts = is_array($recent) && ($recent['until'] ?? 0) > time()
                ? (int) $recent['count'] : 0;
            $limit = (int) $this->rc->config->get('login_rate_limit', 3);
            if (($user && $user->is_locked()) || $attempts >= ($limit > 0 ? $limit : 3)) {
                return false;
            }

            $options = (array) $this->rc->config->get('imap_conn_options', []);
            rcube_utils::parse_socket_options($options, $host);
            $options['ssl']['verify_peer'] = true;
            $options['ssl']['verify_peer_name'] = true;
            $options['ssl']['allow_self_signed'] = false;

            $ok = $imap->connect($host, $login, $password, [
                'port' => $port,
                'ssl_mode' => $scheme === 'imaps' ? 'ssl' : $scheme,
                'socket_options' => $options,
                'timeout' => 8,
            ]);
            if (!$ok) {
                $cache->set('failures', ['count' => $attempts + 1, 'until' => time() + 60]);
                if ($user) {
                    $user->failed_login();
                }
                return false;
            }

            $cache->remove('failures');
            return true;
        } catch (Throwable $e) {
            return false;
        } finally {
            $imap->closeConnection();
        }
    }

    /** Standalone, script-free form. No message HTML or mailbox scripts on this page. */
    private function show_admin_form(bool $failed): void
    {
        $label = fn ($key) => html::quote($this->gettext($key));
        $title = $label('admin_title');
        $target = html::quote($this->current_login());
        $submit = html::quote($this->rc->url(['_task' => 'mail', '_admin' => 1]));
        $cancel = html::quote($this->rc->url(['_task' => 'mail']));
        $token = html::quote($this->rc->get_request_token());
        $css = html::quote($this->rc->output->asset_url($this->url('mailfolderaccess.css')));
        $lang = html::quote(str_replace('_', '-', $_SESSION['language'] ?? 'pt_BR'));
        $error = $failed ? '<p role="alert">' . $label('admin_denied') . '</p>' : '';

        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store');
        header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
        header('Referrer-Policy: no-referrer');
        echo <<<HTML
<!doctype html>
<html lang="{$lang}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$title}</title>
<link rel="stylesheet" href="{$css}">
</head>
<body class="mailfolderaccess-admin">
<main>
<h1>{$title}</h1>
<p>{$label('admin_target')} <strong>{$target}</strong></p>
{$error}
<form action="{$submit}" method="post" autocomplete="off">
<input type="hidden" name="_token" value="{$token}">
<label>{$label('admin_email')}<input type="email" name="_admin_user" autocomplete="off" required autofocus></label>
<label>{$label('admin_password')}<input type="password" name="_admin_password" autocomplete="off" required></label>
<button type="submit">{$label('admin_submit')}</button>
<a href="{$cancel}">{$label('cancel')}</a>
</form>
</main>
</body>
</html>
HTML;
        exit;
    }
}
