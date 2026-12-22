<?php

// Run with php tests/admin_access.php. No mailbox, password or database is needed.
if (PHP_SAPI !== 'cli') {
    exit;
}

require_once __DIR__ . '/../AdminAccess.php';

$plugin = new class {
    use MailFolderAdminAccess;

    public $rc;
    public $allowed = ['admin@example.invalid'];
    public $mailbox = 'review@example.invalid';

    public function __construct()
    {
        $this->rc = (object) ['user' => (object) ['ID' => 7]];
    }

    private function current_login()
    {
        return $this->mailbox;
    }

    private function is_allowed_admin($login)
    {
        return in_array($login, $this->allowed, true);
    }

    public function check($expected, $reason)
    {
        if ($this->is_admin_mode() !== $expected) {
            throw new RuntimeException($reason);
        }
    }
};

$_SESSION = [];
$plugin->check(false, 'No grant');
$plugin->mailbox = 'admin@example.invalid';
$plugin->check(false, 'A matching mailbox login alone must not unlock the folders');
$_SESSION['mailfolderaccess_admin'] = $plugin->mailbox;
$plugin->check(false, 'Reject legacy grants that did not verify a password');

$plugin->mailbox = 'review@example.invalid';
$_SESSION['mailfolderaccess_admin'] = [
    'login' => 'admin@example.invalid',
    'mailbox' => $plugin->mailbox,
    'user_id' => 7,
    'expires' => time() + 900,
];
$plugin->check(true, 'An authorized administrator may review the current mailbox');
$plugin->rc->user->ID = 8;
$plugin->check(false, 'Reject a different Roundcube account');
$plugin->rc->user->ID = 7;
$plugin->mailbox = 'another@example.invalid';
$plugin->check(false, 'Reject a different mailbox login');
$plugin->mailbox = 'review@example.invalid';
$plugin->allowed = [];
$plugin->check(false, 'Revoking the administrator must invalidate an existing grant');
$plugin->allowed = ['admin@example.invalid'];
$_SESSION['mailfolderaccess_admin']['expires'] = time() - 1;
$plugin->check(false, 'An expired grant must no longer work');
echo "Admin access checks passed.\n";
