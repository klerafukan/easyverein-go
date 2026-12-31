<?php
/** Run with php tests/oidc-linking.php. No WordPress database required. */
define('ABSPATH', __DIR__);
define('DB_NAME', 'fixture');

require __DIR__ . '/../includes/evg-utils.php';

$wpdb = new class {
    public $prefix = 'test_';
    public $users = 'test_users';
    public $members = [];
    public $known_ids = [];
    public $last_error = "";

    public function prepare($sql, ...$args) { return $sql; }
    public function get_var($sql) { return strpos($sql, 'LOCK(') !== false ? 1 : ($this->members[0] ?? null); }
    public function get_row($sql) {
        if (!$this->known_ids) return null;
        return (object)['member_id' => $this->known_ids[0], 'first_name' => 'Anna', 'family_name' => 'Muster', 'email_private' => 'shared@example.test'];
    }
    public function get_col($sql) { return strpos($sql, $this->users) !== false ? array_keys($GLOBALS['accounts']) : $this->members; }
};
$accounts = [];
function sanitize_text_field($value) { return trim($value); }
function sanitize_email($value) { $value = trim($value); return strpos($value, '@') ? $value : ''; }
function get_users($args) {
    return array_keys(array_filter($GLOBALS['accounts'], fn($meta) => ($meta[$args['meta_key']] ?? '') === $args['meta_value']));
}
function get_user_by($field, $value) { return isset($GLOBALS['accounts'][7]) ? (object)['ID' => 7] : false; }
function get_userdata($id) { return (object)['ID' => $id]; }
function get_user_meta($id, $key, $single) { return $GLOBALS['accounts'][$id][$key] ?? ''; }
function update_user_meta($id, $key, $value) { $GLOBALS['accounts'][$id][$key] = $value; return true; }
function user_can($user, $cap) { return $GLOBALS['accounts'][$user->ID]['privileged'] ?? false; }
function wp_generate_password(...$args) { return 'fixture'; }
function wp_insert_user($args) {
    $GLOBALS['inserted'] = $args;
    $id = $GLOBALS['accounts'] ? max(array_keys($GLOBALS['accounts'])) + 1 : 7;
    $GLOBALS['accounts'][$id] = [];
    return $id;
}
ini_set('error_log', '/dev/null');
function is_wp_error($value) { return false; }
function check($condition, $label) {
    if (!$condition) { fwrite(STDERR, "FAIL: $label\n"); exit(1); }
    echo "OK: $label\n";
}
$profile = ['email' => 'shared@example.test', 'email_verified' => true];
$wpdb->members = ['101', '102'];
check(evg_find_or_provision_oidc_user('new', $profile) === null && !$accounts, 'Shared email cannot create a link');
$accounts = [7 => ['evg_oidc_sub' => 'known', 'evg_member_id' => '101']];
check(evg_find_or_provision_oidc_user('known', $profile) === 7, 'Existing subject still resolves');
$wpdb->members = ['101'];
check(evg_find_or_provision_oidc_user('different', $profile) === null && $accounts[7]['evg_oidc_sub'] === 'known', 'Different subject cannot replace an existing link');
$accounts = [7 => ['evg_member_id' => '102']];
check(evg_find_or_provision_oidc_user('new', $profile) === null && $accounts[7]['evg_member_id'] === '102', 'Conflicting member link is preserved');
$accounts = [7 => ['evg_member_id' => '101', 'privileged' => true]];
check(evg_find_or_provision_oidc_user('new', $profile) === null, 'Privileged account requires manual linking');
$accounts = [];
check(evg_find_or_provision_oidc_user('new', $profile) === 7 && $accounts[7]['evg_member_id'] === '101', 'Unique email provisions the correct member');
$accounts = [7 => [], 8 => []];
check(evg_find_or_provision_oidc_user('new', $profile) === null, 'Duplicate WordPress email requires manual linking');
$accounts = [7 => ['evg_oidc_sub' => 'duplicate'], 8 => ['evg_oidc_sub' => 'duplicate']];
check(evg_find_or_provision_oidc_user('duplicate', $profile) === null, 'Duplicate subject is ambiguous');
$accounts = [7 => ['evg_member_id' => '101']];
$wpdb->members = [];
check(evg_find_or_provision_oidc_user('new', $profile) === null, 'Existing WordPress metadata cannot bypass membership lookup');
$wpdb->members = ['101'];
check(evg_find_or_provision_oidc_user('new', ['email'=>'shared@example.test','email_verified'=>false]) === null, 'Explicitly unverified email is rejected');

// sub ist die easyVerein-Mitglieds-ID: Familien mit geteilter E-Mail, Logins ohne E-Mail.
$profile = ['email' => 'shared@example.test', 'email_verified' => true];
$wpdb->members = ['101', '102', '103'];
$wpdb->known_ids = ['102'];
$accounts = [7 => ['evg_member_id' => '102']];
check(evg_find_or_provision_oidc_user('102', $profile) === 7 && $accounts[7]['evg_oidc_sub'] === '102', 'Shared email links the account of the member named by sub');
$accounts = [7 => ['evg_member_id' => '102']];
check(evg_find_or_provision_oidc_user('102', ['email' => 'anna.muster.1983']) === 7, 'Login without email still links by member id');
$accounts = [7 => ['evg_member_id' => '102', 'privileged' => true]];
check(evg_find_or_provision_oidc_user('102', $profile) === null && !isset($accounts[7]['evg_oidc_sub']), 'Privileged member account still requires manual linking');
$accounts = [7 => ['evg_member_id' => '102'], 8 => ['evg_member_id' => '102']];
check(evg_find_or_provision_oidc_user('102', $profile) === null, 'Two accounts for one member are ambiguous');
$wpdb->known_ids = ['101'];
$accounts = [7 => ['evg_member_id' => '102']];
check(evg_find_or_provision_oidc_user('101', $profile) === 8 && $accounts[7] === ['evg_member_id' => '102'], 'Sibling with shared email gets an own account, the other one stays untouched');
check($accounts[8] === ['evg_member_id' => '101', 'evg_oidc_sub' => '101'] && $inserted['user_email'] === '' && $inserted['user_login'] === 'mitglied-101' && $inserted['display_name'] === 'Anna Muster', 'Own account has no email and carries the member name');
check(evg_find_or_provision_oidc_user('101', $profile) === 8 && count($accounts) === 2, 'Second login reuses the own account');
$accounts = [7 => ['evg_member_id' => '102', 'evg_oidc_sub' => '102']];
check(evg_find_or_provision_oidc_user('101', $profile) === 8 && $accounts[7]['evg_oidc_sub'] === '102', 'Linked sibling account stays untouched');
$accounts = [7 => ['evg_member_id' => '102', 'privileged' => true]];
check(evg_find_or_provision_oidc_user('101', $profile) === 8, 'Privileged account of another member does not block the login');
$accounts = [7 => ['privileged' => true]];
check(evg_find_or_provision_oidc_user('101', $profile) === null && count($accounts) === 1 && evg_oidc_reject_reason() === 'protected', 'Privileged account without member id still requires manual linking');
$accounts = [7 => ['evg_member_id' => '102'], 8 => ['evg_member_id' => '103']];
check(evg_find_or_provision_oidc_user('101', $profile) === 9, 'Several foreign accounts with the same email do not block the login');
$accounts = [7 => [], 8 => []];
check(evg_find_or_provision_oidc_user('101', $profile) === null && evg_oidc_reject_reason() === 'ambiguous', 'Several unowned accounts with the same email are ambiguous');
$accounts = [];
check(evg_find_or_provision_oidc_user('101', $profile) === 7 && $accounts[7]['evg_member_id'] === '101', 'Member without account is provisioned for the sub member');
$accounts = [];
check(evg_find_or_provision_oidc_user('101', ['email' => 'anna.muster.1983']) === 7 && $inserted['user_email'] === '' && $accounts[7]['evg_member_id'] === '101', 'Known member without usable email gets an account without email');
$accounts = [7 => []];
check(evg_find_or_provision_oidc_user('101', ['email' => 'anna.muster.1983']) === null && !$accounts[7] && evg_oidc_reject_reason() === 'protected', 'Unowned account with the listed email is neither linked nor duplicated without a confirmed email');
$wpdb->known_ids = [];
$wpdb->members = ['101', '102'];
$accounts = [7 => ['evg_member_id' => '102']];
check(evg_find_or_provision_oidc_user('999', $profile) === null, 'Unknown numeric sub falls back to the email rule');
$accounts = [7 => ['evg_member_id' => '102']];
$wpdb->members = ['101'];
check(evg_find_or_provision_oidc_user('new', $profile) === null && count($accounts) === 1, 'Email rule never creates a second account');
$wpdb->members = [];
check(evg_find_or_provision_oidc_user('999', $profile) === null && evg_oidc_reject_reason() === 'no_member' && evg_oidc_reject_message('no_member') !== '', 'Unknown person gets a readable reason');
$wpdb->known_ids = ['101'];
$accounts = [];
check(evg_find_or_provision_oidc_user('101', $profile) === 7 && evg_oidc_reject_reason() === '', 'A successful login clears the reason');
